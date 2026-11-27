<?php

declare(strict_types=1);

/*
 * Alter Alias → Weiterleitung auch bei „Mehrere bearbeiten" (DC_Table::editAll, Felder heißen <feld>_<id>).
 * Kai, 27.11.2026: „mehrere seitenaliase per Mehrere bearbeiten geändert, aber die alten alias wurden nicht
 * als weiterleitung übernommen".
 *
 * Ruft den Listener direkt auf, mit einem DataContainer-Stub (ohne Backend-Login). Legt eine Wegwerf-Seite
 * an und räumt sie am Ende weg.
 *
 * Aufruf aus der Projektwurzel:
 *   /Applications/MAMP/bin/php/php8.4.17/bin/php ../packagist-git/contao-alias-redirect/tests/editall-suite.php
 */

use Contao\DataContainer;
use Contao\Input;
use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Gozi\AliasRedirectBundle\EventListener\PageAliasListener;
use Gozi\AliasRedirectBundle\Service\AliasBelegung;
use Gozi\AliasRedirectBundle\Service\AliasIndex;
use Gozi\AliasRedirectBundle\Service\AliasRedirects;
use Symfony\Component\Console\Input\ArgvInput;

require getcwd().'/vendor/autoload.php';
$kernel = ContaoKernel::fromInput(getcwd(), new ArgvInput([]));
$kernel->boot();
$c = $kernel->getContainer();
$c->get('contao.framework')->initialize();
$db = $c->get('database_connection');

$pass = 0; $fail = 0;
function ok(bool $cond, string $name, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { ++$pass; echo "  ✅ $name\n"; } else { ++$fail; echo "  ❌ $name".($detail ? " — $detail" : '')."\n"; }
}

/** DataContainer ohne Rechteprüfung: liefert den Datensatz direkt aus der DB. */
final class StubDc extends DataContainer
{
    public function __construct(int $id, private readonly \Doctrine\DBAL\Connection $verbindung)
    {
        $this->intId = $id;
        $this->strTable = 'tl_page';
    }

    public function getCurrentRecord(int|string|null $id = null, string|null $table = null): array|null
    {
        $r = $this->verbindung->fetchAssociative('SELECT * FROM tl_page WHERE id = ?', [$id ?: $this->intId]);

        return false === $r ? null : $r;
    }

    public function getPalette()
    {
        return '';
    }

    protected function save($varValue)
    {
    }
}

$svc = new AliasRedirects($db);
$index = new AliasIndex($db, $svc);
$listener = new PageAliasListener($svc, $db, $index, new AliasBelegung($db, $svc));

$root = (int) $db->fetchOne("SELECT id FROM tl_page WHERE type = 'root' AND published = 1 ORDER BY sorting LIMIT 1");
$db->insert('tl_page', ['pid' => $root, 'sorting' => 999999, 'tstamp' => time(), 'title' => 'ZZZ editAll-Test', 'alias' => 'zzz-ea-a1', 'type' => 'regular', 'published' => 1]);
$seite = (int) $db->lastInsertId();
register_shutdown_function(static function () use ($db, $seite, $index): void { if ($seite > 0) { $db->delete('tl_page', ['id' => $seite]); $index->seiteWeg($seite); echo "\n(aufgeraeumt: Testseite #$seite)\n"; } });
$dc = new StubDc($seite, $db);
$liste = static fn (): array => (array) unserialize((string) $db->fetchOne('SELECT gozi_redirects FROM tl_page WHERE id = ?', [$seite]) ?: 'a:0:{}');

/** Ein Speichervorgang: Alias-Callback, Alias schreiben, onsubmit — wie DC_Table es je Datensatz tut. */
$speichern = static function (string $neu) use ($listener, $dc, $db, $seite): void {
    $listener->beiAliasWechsel($neu, $dc);
    $db->update('tl_page', ['alias' => $neu], ['id' => $seite]);
    $listener->schalterZuruecksetzen($dc);
};

echo "## Mehrere bearbeiten, nur Feld „Alias“ ausgewählt\n";
Input::setGet('act', 'editAll');
$speichern('zzz-ea-a2');
ok(['zzz-ea-a1'] === $liste(), 'alter Alias zzz-ea-a1 steht in der Weiterleitungsliste', json_encode($liste()));
ok($svc->finde('zzz-ea-a1') === $seite, 'finde(zzz-ea-a1) → Testseite (Index aktualisiert)');

echo "\n## Mehrere bearbeiten, „Alias“ und „Weiterleitungen“ ausgewählt\n";
Input::setPost('gozi_redirects_'.$seite, $liste());
$listener->beiAliasWechsel('zzz-ea-a3', $dc);
$imFormular = Input::post('gozi_redirects_'.$seite);
ok(\is_array($imFormular) && ['zzz-ea-a2', 'zzz-ea-a1'] === $imFormular, 'alter Alias zzz-ea-a2 landet im Formularfeld gozi_redirects_<id>', json_encode($imFormular));
ok(null === Input::post('gozi_redirects'), 'Feld ohne Endung bleibt unberührt');
$db->update('tl_page', ['alias' => 'zzz-ea-a3', 'gozi_redirects' => serialize($imFormular)], ['id' => $seite]);
$listener->schalterZuruecksetzen($dc);
ok(['zzz-ea-a2', 'zzz-ea-a1'] === $liste(), 'kein doppelter Eintrag durch den onsubmit-Weg', json_encode($liste()));
Input::setPost('gozi_redirects_'.$seite, null);

echo "\n## Mehrere bearbeiten mit „Keine Weiterleitung“\n";
Input::setPost('gozi_noRedirect_'.$seite, '1');
$speichern('zzz-ea-a4');
ok(!\in_array('zzz-ea-a3', $liste(), true), 'Schalter mit Endung wird beachtet: zzz-ea-a3 nicht übernommen', json_encode($liste()));
Input::setPost('gozi_noRedirect_'.$seite, null);

echo "\n## Einzeln bearbeiten (unverändert)\n";
Input::setGet('act', 'edit');
Input::setPost('gozi_redirects', $liste());
$listener->beiAliasWechsel('zzz-ea-a5', $dc);
$einzeln = Input::post('gozi_redirects');
ok(\is_array($einzeln) && 'zzz-ea-a4' === ($einzeln[0] ?? null), 'alter Alias zzz-ea-a4 im Formularfeld gozi_redirects', json_encode($einzeln));

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail > 0 ? 1 : 0);
