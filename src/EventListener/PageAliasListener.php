<?php

declare(strict_types=1);

namespace Gozi\AliasRedirectBundle\EventListener;

use Contao\CoreBundle\DataContainer\PaletteManipulator;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;
use Contao\Input;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Gozi\AliasRedirectBundle\Service\AliasBelegung;
use Gozi\AliasRedirectBundle\Service\AliasIndex;
use Gozi\AliasRedirectBundle\Service\AliasRedirects;

/**
 * Haengt sich an tl_page: alter Alias → in die Weiterleitungsliste, Einmal-Schalter, Liste bereinigen.
 *
 * Reihenfolge ist die Sicherung: Contao verarbeitet die Felder in Palettenreihenfolge, und die Liste
 * steht HINTER dem Alias. Der Alias-Callback legt den alten Alias in das Formularfeld der Liste; die
 * Liste wird danach als Teil DESSELBEN Speichervorgangs geschrieben — eine Aenderung, eine Version.
 */
final class PageAliasListener
{
    public function __construct(
        private readonly AliasRedirects $redirects,
        private readonly Connection $db,
        private readonly AliasIndex $index,
        private readonly AliasBelegung $belegung,
    ) {
    }

    /** @var array<int,string> Alias je Seite beim Laden des Formulars — für „Version wiederherstellen". */
    private array $aliasVorher = [];

    /**
     * Alte Aliase aus „Mehrere bearbeiten", deren Weiterleitungsliste NICHT im Formular steht (nur „Alias"
     * ausgewählt). Sie werden im onsubmit derselben Seite direkt geschrieben.
     *
     * @var array<int,array{alt:string,neu:string}>
     */
    private array $offen = [];

    /**
     * Name eines Feldes im abgeschickten Formular. „Mehrere bearbeiten" (DC_Table::editAll) haengt die
     * Datensatz-ID an: alias_123, gozi_redirects_123 (DC_Table.php, strInputName = $v . '_' . $intId).
     * Ohne diese Endung lief der alte Alias dort ins Leere (Kai, 27.11.2026).
     */
    private function postName(string $feld, DataContainer $dc): string
    {
        return 'editAll' === Input::get('act') ? $feld.'_'.(int) $dc->id : $feld;
    }

    /** Beide Felder hinter dem Alias — in JEDER Palette, die einen Alias hat (regular, forward, root, …). */
    #[AsCallback(table: 'tl_page', target: 'config.onload')]
    public function felderEinhaengen(?DataContainer $dc = null): void
    {
        // Den Alias VOR einer Wiederherstellung merken: Contaos onrestore_version kennt nur die
        // wiederhergestellten Daten, nicht den Stand davor (terminal42 löscht an dieser Stelle den
        // Router-Cache — bei uns fehlte der Callback ganz, 06.09.2026).
        if (null !== $dc && $dc->id) {
            $alias = $this->db->fetchOne('SELECT alias FROM tl_page WHERE id = ?', [(int) $dc->id]);
            if (\is_string($alias)) {
                $this->aliasVorher[(int) $dc->id] = $alias;
            }
        }
        foreach ($GLOBALS['TL_DCA']['tl_page']['palettes'] ?? [] as $name => $palette) {
            if ('__selector__' === $name || !\is_string($palette) || !preg_match('/\balias\b/', $palette)) {
                continue;
            }
            PaletteManipulator::create()
                ->addField(['gozi_noRedirect', 'gozi_redirects'], 'alias', PaletteManipulator::POSITION_AFTER)
                ->applyToPalette($name, 'tl_page');
        }
    }

    /**
     * Nach Contaos eigener Alias-Pruefung (generateAlias, Prioritaet 0): der alte Alias wandert in die
     * Liste — ueber das Formular, damit er im selben Speichervorgang landet. Der Einmal-Schalter kommt
     * ebenfalls aus dem Formular und gilt fuer DIESES Speichern.
     */
    #[AsCallback(table: 'tl_page', target: 'fields.alias.save', priority: -10)]
    public function beiAliasWechsel(mixed $value, DataContainer $dc): mixed
    {
        $aktuell = $dc->getCurrentRecord();
        $alt = (string) ($aktuell['alias'] ?? '');
        $neu = (string) $value;
        $seite = (int) $dc->id;
        $wurzel = $this->belegung->wurzel($seite);

        // Doppelte Seitenpfade unter Seiten prueft Contao selbst (Prioritaet 0). Hier: steht der neue
        // Alias anderswo als Weiterleitung oder als Pfad einer Uebersetzung? Der Alias einer Seite ist in
        // jeder Sprache eine Adresse (gozi-i18nl10n loest /<sprache>/<alias> auch gegen tl_page auf).
        $this->belegung->pruefeSeitenpfad($neu, $wurzel, null, $seite, $neu !== $alt);

        if ('' !== $alt && $alt !== $neu && !Input::post($this->postName('gozi_noRedirect', $dc))) {
            // Traegt eine andere Seite den alten Alias noch, ist er nicht frei geworden. Als Weiterleitung
            // waere er jetzt tot und spaeter, sobald die andere Seite umbenannt wird, mehrdeutig.
            $belegt = $this->belegung->wer($alt, $wurzel, null, true, $seite);
            if ([] === $belegt) {
                $feld = $this->postName(AliasRedirects::FELD, $dc);
                $imFormular = 'editAll' !== Input::get('act') || null !== Input::post($feld);
                if ($imFormular) {
                    $liste = Input::post($feld) ?? ($aktuell[AliasRedirects::FELD] ?? null);
                    Input::setPost($feld, $this->redirects->mitAltemAlias($liste, $alt, $neu));
                } else {
                    // „Mehrere bearbeiten" nur mit dem Alias: die Liste wird nicht gespeichert, also direkt.
                    $this->offen[$seite] = ['alt' => $alt, 'neu' => $neu];
                }
            } else {
                $this->belegung->melde(sprintf($this->belegung->text('alterAliasBelegt'), $alt, $this->belegung->beschreibe($belegt, true)));
            }
        }

        return $value;
    }

    /** Was der Redakteur in die Liste tippt, wird bereinigt: Schraegstriche, Leere, Doppelte, der eigene Alias. */
    #[AsCallback(table: 'tl_page', target: 'fields.gozi_redirects.save')]
    public function listeBereinigen(mixed $value, DataContainer $dc): mixed
    {
        $aktuellerAlias = (string) (Input::post($this->postName('alias', $dc)) ?? ($dc->getCurrentRecord()['alias'] ?? ''));
        $liste = $this->redirects->bereinige($value, $aktuellerAlias);
        $seite = (int) $dc->id;
        // Eine Weiterleitung an der Seite gilt in jeder Sprache (AliasIndex::finde).
        $this->belegung->pruefeListe($liste, $this->belegung->wurzel($seite), null, $seite, $dc->getCurrentRecord()[AliasRedirects::FELD] ?? null);

        return [] === $liste ? null : serialize($liste);
    }

    /** Der Einmal-Schalter wird nach dem Speichern zurueckgesetzt — er soll nicht still fuer immer gelten. */
    #[AsCallback(table: 'tl_page', target: 'config.onsubmit', priority: -32)]
    public function schalterZuruecksetzen(DataContainer $dc): void
    {
        if ($dc->id) {
            $seite = (int) $dc->id;
            if (isset($this->offen[$seite])) {
                ['alt' => $alt, 'neu' => $neu] = $this->offen[$seite];
                unset($this->offen[$seite]);
                $bestand = $this->db->fetchOne('SELECT '.AliasRedirects::FELD.' FROM tl_page WHERE id = ?', [$seite]);
                $liste = $this->redirects->mitAltemAlias(false === $bestand ? null : $bestand, $alt, $neu);
                $this->db->update('tl_page', [AliasRedirects::FELD => [] === $liste ? null : serialize($liste)], ['id' => $seite]);
            }
            $this->db->update('tl_page', ['gozi_noRedirect' => 0], ['id' => $seite]);
            $this->index->seiteNeu($seite);
        }
    }

    #[AsCallback(table: 'tl_page', target: 'config.ondelete')]
    public function beiLoeschen(DataContainer $dc): void
    {
        if ($dc->id) {
            $this->index->seiteWeg((int) $dc->id);
        }
    }

    /**
     * Version wiederherstellen ist ein Alias-Wechsel ohne Formular: der Alias von vorher wandert in die
     * Liste der wiederhergestellten Fassung, und der Stand wird als neue Version festgehalten.
     *
     * @param array<string,mixed> $data die wiederhergestellten Felder
     */
    #[AsCallback(table: 'tl_page', target: 'config.onrestore_version')]
    public function beiWiederherstellung(string $table, int $pid, int $version, array $data): void
    {
        $vorher = $this->aliasVorher[$pid] ?? '';
        $neu = (string) ($data['alias'] ?? '');
        $gewechselt = '' !== $vorher && '' !== $neu && $vorher !== $neu;
        // Wie beim Umbenennen: nur ein frei gewordener Alias wird zur Weiterleitung.
        $belegt = $gewechselt ? $this->belegung->wer($vorher, $this->belegung->wurzel($pid), null, true, $pid) : [];
        if ([] !== $belegt) {
            $this->belegung->melde(sprintf($this->belegung->text('alterAliasBelegt'), $vorher, $this->belegung->beschreibe($belegt, true)));
        } elseif ($gewechselt) {
            $liste = $this->redirects->mitAltemAlias($data[AliasRedirects::FELD] ?? null, $vorher, $neu);
            $this->db->update('tl_page', [AliasRedirects::FELD => serialize($liste), 'tstamp' => time()], ['id' => $pid]);
            // Als Version festhalten — im Backend; ohne Sitzung (Kommandozeile) bleibt es beim Datensatz.
            try {
                (new Versions('tl_page', $pid))->create(true);
            } catch (\Throwable) {
            }
        }
        $this->index->seiteNeu($pid);
    }
}
