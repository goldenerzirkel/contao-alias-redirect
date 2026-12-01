<?php

declare(strict_types=1);

namespace Gozi\AliasRedirectBundle\Command;

use Contao\StringUtil;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Gozi\AliasRedirectBundle\Service\AliasBelegung;
use Gozi\AliasRedirectBundle\Service\AliasIndex;
use Gozi\AliasRedirectBundle\Service\AliasRedirects;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Alte Aliase aus der Versionsgeschichte (tl_version) nachtragen.
 *
 * Anlass (Kai, 27.11.2026): Aliase, die per „Mehrere bearbeiten“ geaendert wurden, landeten bis zum Fix
 * 533e3f2 nicht in der Weiterleitungsliste. Contao legt bei jedem Speichern eine Version an — aus zwei
 * aufeinanderfolgenden Versionen mit verschiedenem Alias laesst sich der verlorene alte Alias ablesen.
 *
 * Es gelten dieselben Regeln wie beim Umbenennen im Backend: nur ein frei gewordener Alias wird zur
 * Weiterleitung (AliasBelegung::wer), nicht der aktuelle Alias der Seite, keine Doppelten.
 *
 * Ohne --schreiben nur Vorschau. Ein absichtlich gesetztes „Keine Weiterleitung“ ist in den Versionen nicht
 * erkennbar (der Schalter wird nach dem Speichern zurueckgesetzt) — deshalb Vorschau lesen und Seiten bei
 * Bedarf mit --ohne ausnehmen.
 */
#[AsCommand(name: 'gozi:alias-redirect:nachtragen', description: 'Alte Seiten-Aliase aus tl_version als Weiterleitung nachtragen (Vorschau, mit --schreiben ausführen).')]
class BackfillFromVersionsCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly AliasRedirects $redirects,
        private readonly AliasIndex $index,
        private readonly AliasBelegung $belegung,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('seit', null, InputOption::VALUE_REQUIRED, 'Alias-Wechsel ab diesem Zeitpunkt (z. B. 2026-11-27 oder "2026-11-27 10:00")')
            ->addOption('bis', null, InputOption::VALUE_REQUIRED, 'Alias-Wechsel bis zu diesem Zeitpunkt (Vorgabe: jetzt)')
            ->addOption('seite', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Nur diese Seiten-ID(s)')
            ->addOption('ohne', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Diese Seiten-ID(s) auslassen')
            ->addOption('schreiben', null, InputOption::VALUE_NONE, 'Wirklich eintragen (ohne: nur Vorschau)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $seit = $this->zeit($input->getOption('seit'));
        $bis = null === $input->getOption('bis') ? time() : $this->zeit($input->getOption('bis'));
        if (null === $seit || null === $bis) {
            $io->error('--seit ist Pflicht, --seit/--bis brauchen ein Datum wie 2026-11-27 oder "2026-11-27 10:00".');

            return Command::INVALID;
        }
        $nur = array_map('intval', (array) $input->getOption('seite'));
        $ohne = array_map('intval', (array) $input->getOption('ohne'));
        $schreiben = (bool) $input->getOption('schreiben');

        // Seiten mit mindestens einer Version im Zeitraum
        $sql = "SELECT DISTINCT pid FROM tl_version WHERE fromTable = 'tl_page' AND tstamp BETWEEN ? AND ?";
        $params = [$seit, $bis];
        $types = [];
        if ([] !== $nur) {
            $sql .= ' AND pid IN (?)';
            $params[] = $nur;
            $types = [2 => ArrayParameterType::INTEGER];
        }
        $seiten = array_map('intval', $this->db->fetchFirstColumn($sql, $params, $types));

        $zeilen = [];
        $ohneVorgaenger = [];
        $geaendert = 0;

        // Erster Durchgang: Seiten und Wechsel einsammeln. Haben zwei Seiten desselben Baums denselben alten
        // Alias getragen, gehoert er der Seite, die ihn ZULETZT trug — das ist die Adresse, die zuletzt
        // oeffentlich war. Ohne diesen Abgleich sah wer() nur die Datenbank: die Vorschau trug den Alias bei
        // beiden ein, --schreiben dann nur bei der zuerst verarbeiteten Seite (live gesehen, 01.12.2026).
        $plan = [];
        $letzterTraeger = [];
        foreach ($seiten as $seite) {
            if (\in_array($seite, $ohne, true)) {
                continue;
            }
            $datensatz = $this->db->fetchAssociative('SELECT alias, title, '.AliasRedirects::FELD.' FROM tl_page WHERE id = ?', [$seite]);
            if (false === $datensatz) {
                continue; // Seite inzwischen geloescht
            }
            $wurzel = $this->belegung->wurzel($seite);
            $wechsel = $this->wechsel($seite, $seit, $bis, $ohneVorgaenger);
            foreach ($wechsel as [$zeit, $alt]) {
                $schluessel = $wurzel.'|'.$alt;
                if ($alt !== (string) $datensatz['alias'] && ($letzterTraeger[$schluessel][1] ?? -1) < $zeit) {
                    $letzterTraeger[$schluessel] = [$seite, $zeit];
                }
            }
            $plan[] = [$seite, $datensatz, $wurzel, $wechsel];
        }

        foreach ($plan as [$seite, $datensatz, $wurzel, $wechsel]) {
            $aktuell = (string) $datensatz['alias'];
            $liste = $this->redirects->bereinige($datensatz[AliasRedirects::FELD], $aktuell);
            $vorher = $liste;

            foreach ($wechsel as [$zeit, $alt, $neu, $user]) {
                $zeile = [$seite, html_entity_decode((string) $datensatz['title'], \ENT_QUOTES | \ENT_HTML5), date('d.m.Y H:i', $zeit), $user, $alt, $neu];
                $traeger = $letzterTraeger[$wurzel.'|'.$alt][0] ?? $seite;
                if ($alt === $aktuell) {
                    $zeilen[] = [...$zeile, 'übersprungen: ist wieder der aktuelle Alias'];
                } elseif (\in_array($alt, $liste, true)) {
                    $zeilen[] = [...$zeile, 'schon in der Liste'];
                } elseif ($traeger !== $seite) {
                    $zeilen[] = [...$zeile, 'übersprungen: später von Seite '.$traeger.' getragen, geht dorthin'];
                } elseif ([] !== ($belegt = $this->belegung->wer($alt, $wurzel, null, true, $seite))) {
                    $zeilen[] = [...$zeile, 'übersprungen: belegt von '.$this->belegung->beschreibe($belegt)];
                } else {
                    $liste = $this->redirects->mitAltemAlias($liste, $alt, $aktuell);
                    $zeilen[] = [...$zeile, $schreiben ? 'eingetragen' : 'wird eingetragen'];
                }
            }

            if ($liste !== $vorher) {
                ++$geaendert;
                if ($schreiben) {
                    $this->db->update('tl_page', [AliasRedirects::FELD => serialize($liste), 'tstamp' => time()], ['id' => $seite]);
                    $this->index->seiteNeu($seite);
                }
            }
        }

        if ([] === $zeilen) {
            $io->success(sprintf('Keine Alias-Wechsel zwischen %s und %s gefunden.', date('d.m.Y H:i', $seit), date('d.m.Y H:i', $bis)));
        } else {
            $io->table(['Seite', 'Titel', 'Zeit', 'Benutzer', 'alter Alias', 'neuer Alias', 'Ergebnis'], $zeilen);
        }
        if ([] !== $ohneVorgaenger) {
            $ohneVorgaenger = array_values(array_unique($ohneVorgaenger));
            $io->note(sprintf(
                '%d Seite(n) haben ihre erste Version im Zeitraum (neu angelegt oder ältere Versionen aufgeräumt) — ein Alias-Wechsel mit dieser ersten Version ist nicht ablesbar.%s',
                \count($ohneVorgaenger),
                $output->isVerbose() ? ' Seiten: '.implode(', ', $ohneVorgaenger) : ' IDs mit -v.',
            ));
        }
        if ($schreiben) {
            $io->success(sprintf('%d Seite(n) aktualisiert, Index neu geschrieben.', $geaendert));
        } elseif ($geaendert > 0) {
            $io->note(sprintf('Vorschau: %d Seite(n) würden geändert. Mit --schreiben ausführen.', $geaendert));
        }

        return Command::SUCCESS;
    }

    /**
     * Alias-Wechsel einer Seite im Zeitraum, chronologisch: [Zeit, alter Alias, neuer Alias, Benutzer].
     * Verglichen wird jede Version im Zeitraum mit ihrer Vorgaengerin — auch einer aelteren als --seit.
     *
     * @param list<int> $ohneVorgaenger
     *
     * @return list<array{int,string,string,string}>
     */
    private function wechsel(int $seite, int $seit, int $bis, array &$ohneVorgaenger): array
    {
        $versionen = $this->db->fetchAllAssociative(
            "SELECT tstamp, username, data FROM tl_version WHERE fromTable = 'tl_page' AND pid = ? AND tstamp <= ? ORDER BY version",
            [$seite, $bis],
        );
        $wechsel = [];
        $vorher = null;
        foreach ($versionen as $v) {
            $daten = StringUtil::deserialize($v['data'], true);
            $alias = trim((string) ($daten['alias'] ?? ''), '/ ');
            $imZeitraum = (int) $v['tstamp'] >= $seit;
            if ($imZeitraum && null === $vorher) {
                $ohneVorgaenger[] = $seite;
            }
            if ($imZeitraum && null !== $vorher && '' !== $vorher && '' !== $alias && $vorher !== $alias) {
                $wechsel[] = [(int) $v['tstamp'], $vorher, $alias, (string) $v['username']];
            }
            $vorher = $alias;
        }

        return $wechsel;
    }

    private function zeit(mixed $wert): ?int
    {
        if (!\is_string($wert) || '' === trim($wert)) {
            return null;
        }
        $zeit = strtotime($wert);

        return false === $zeit ? null : $zeit;
    }
}
