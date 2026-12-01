<?php

declare(strict_types=1);

/*
 * gozi:alias-redirect:nachtragen — alte Aliase aus tl_version als Weiterleitung nachtragen.
 *
 * Legt Wegwerf-Seiten und -Versionen an und räumt sie am Ende weg.
 *
 * Aufruf aus der Projektwurzel:
 *   /Applications/MAMP/bin/php/php8.4.17/bin/php ../packagist-git/contao-alias-redirect/tests/nachtragen-suite.php
 */

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Gozi\AliasRedirectBundle\Command\BackfillFromVersionsCommand;
use Gozi\AliasRedirectBundle\Service\AliasBelegung;
use Gozi\AliasRedirectBundle\Service\AliasIndex;
use Gozi\AliasRedirectBundle\Service\AliasRedirects;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Tester\CommandTester;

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

$svc = new AliasRedirects($db);
$index = new AliasIndex($db, $svc);
$belegung = new AliasBelegung($db, $svc);
$tester = new CommandTester(new BackfillFromVersionsCommand($db, $svc, $index, $belegung));

$root = (int) $db->fetchOne("SELECT id FROM tl_page WHERE type = 'root' AND published = 1 ORDER BY sorting LIMIT 1");
$seiten = [];
$versionen = [];
register_shutdown_function(static function () use ($db, &$seiten, &$versionen, $index): void {
    foreach ($seiten as $s) { $db->delete('tl_page', ['id' => $s]); $index->seiteWeg($s); }
    foreach ($versionen as $v) { $db->delete('tl_version', ['id' => $v]); }
    echo "\n(aufgeraeumt: ".\count($seiten).' Seiten, '.\count($versionen)." Versionen)\n";
});
$seite = static function (string $alias, ?array $liste = null) use ($db, $root, &$seiten): int {
    $db->insert('tl_page', ['pid' => $root, 'sorting' => 999990 + \count($seiten), 'tstamp' => time(), 'title' => 'ZZZ Nachtrag '.$alias, 'alias' => $alias, 'type' => 'regular', 'published' => 1, 'gozi_redirects' => null === $liste ? null : serialize($liste)]);

    return $seiten[] = (int) $db->lastInsertId();
};
$version = static function (int $pid, int $nr, int $zeit, string $alias) use ($db, &$versionen): void {
    $db->insert('tl_version', ['pid' => $pid, 'tstamp' => $zeit, 'version' => $nr, 'fromTable' => 'tl_page', 'username' => 'test', 'userid' => 0, 'description' => '', 'editUrl' => '', 'active' => 0, 'data' => serialize(['id' => $pid, 'alias' => $alias])]);
    $versionen[] = (int) $db->lastInsertId();
};
$liste = static fn (int $id): array => (array) unserialize((string) $db->fetchOne('SELECT gozi_redirects FROM tl_page WHERE id = ?', [$id]) ?: 'a:0:{}');

$t0 = strtotime('2026-11-20 10:00');
$seit = '2026-11-27';
$tIn = strtotime('2026-11-27 12:00');

// A: a1 (vor dem Zeitraum) → a2 → a3 (im Zeitraum), Liste leer → [a2, a1]
$a = $seite('zzz-nt-a3');
$version($a, 1, $t0, 'zzz-nt-a1');
$version($a, 2, $tIn, 'zzz-nt-a2');
$version($a, 3, $tIn + 60, 'zzz-nt-a3');
// B: b1 → b2 im Zeitraum, b1 trägt aber eine andere Seite → übersprungen
$b = $seite('zzz-nt-b2');
$version($b, 1, $t0, 'zzz-nt-b1');
$version($b, 2, $tIn, 'zzz-nt-b2');
$seite('zzz-nt-b1');
// C: Wechsel vor dem Zeitraum → nicht angefasst
$cc = $seite('zzz-nt-c2');
$version($cc, 1, $t0, 'zzz-nt-c1');
$version($cc, 2, $t0 + 60, 'zzz-nt-c2');
$version($cc, 3, $tIn, 'zzz-nt-c2');
// D: alter Alias steht schon in der Liste → keine Änderung
$d = $seite('zzz-nt-d2', ['zzz-nt-d1']);
$version($d, 1, $t0, 'zzz-nt-d1');
$version($d, 2, $tIn, 'zzz-nt-d2');

$ids = array_map(static fn ($s) => (string) $s, [$a, $b, $cc, $d]);

echo "## Vorschau (ohne --schreiben)\n";
$tester->execute(['--seit' => $seit, '--seite' => $ids]);
$text = $tester->getDisplay();
ok([] === $liste($a), 'Vorschau schreibt nichts', json_encode($liste($a)));
ok(str_contains($text, 'wird eingetragen') && str_contains($text, 'zzz-nt-a2'), 'Vorschau nennt den Wechsel a2 → a3');
ok(str_contains($text, 'belegt von'), 'Vorschau nennt den belegten Alias b1');
ok(!str_contains($text, 'zzz-nt-c1'), 'Wechsel vor dem Zeitraum (c1) erscheint nicht');
ok(str_contains($text, 'schon in der Liste'), 'd1 als schon vorhanden erkannt');

echo "\n## --schreiben\n";
$tester->execute(['--seit' => $seit, '--seite' => $ids, '--schreiben' => true]);
ok(['zzz-nt-a2', 'zzz-nt-a1'] === $liste($a), 'A: a2 und a1 eingetragen', json_encode($liste($a)));
ok($svc->finde('zzz-nt-a1') === $a && $svc->finde('zzz-nt-a2') === $a, 'A: Index findet a1 und a2');
ok([] === $liste($b), 'B: belegter Alias b1 nicht eingetragen', json_encode($liste($b)));
ok([] === $liste($cc), 'C: unverändert', json_encode($liste($cc)));
ok(['zzz-nt-d1'] === $liste($d), 'D: keine Doppelten', json_encode($liste($d)));

echo "\n## Zweiter Lauf ist folgenlos\n";
$tester->execute(['--seit' => $seit, '--seite' => $ids, '--schreiben' => true]);
ok(str_contains($tester->getDisplay(), '0 Seite(n) aktualisiert'), 'nichts mehr zu tun', trim($tester->getDisplay()));

echo "\n## Zwei Seiten trugen nacheinander denselben Alias → die spätere bekommt ihn\n";
// F trug zzz-nt-geteilt bis tIn, G trug ihn danach (tIn+60 bis tIn+120). Live gesehen: Seiten 1501/1530.
$f = $seite('zzz-nt-f-neu');
$version($f, 1, $t0, 'zzz-nt-geteilt');
$version($f, 2, $tIn, 'zzz-nt-f-neu');
$g = $seite('zzz-nt-g-neu');
$version($g, 1, $t0, 'zzz-nt-g-alt');
$version($g, 2, $tIn + 60, 'zzz-nt-geteilt');
$version($g, 3, $tIn + 120, 'zzz-nt-g-neu');
$fg = [(string) $f, (string) $g];
$tester->execute(['--seit' => $seit, '--seite' => $fg]);
$vorschau = $tester->getDisplay();
ok(1 === substr_count($vorschau, 'wird eingetragen') - substr_count($vorschau, 'zzz-nt-g-alt'), 'Vorschau trägt zzz-nt-geteilt nur einmal ein', $vorschau);
ok(str_contains($vorschau, 'später von Seite '.$g), 'Vorschau nennt G als späteren Träger');
$tester->execute(['--seit' => $seit, '--seite' => $fg, '--schreiben' => true]);
ok([] === $liste($f), 'F bekommt den geteilten Alias nicht', json_encode($liste($f)));
ok(['zzz-nt-geteilt', 'zzz-nt-g-alt'] === $liste($g), 'G bekommt ihn (und g-alt)', json_encode($liste($g)));
ok($svc->finde('zzz-nt-geteilt') === $g, 'Index: zzz-nt-geteilt → G');

echo "\n## --ohne\n";
$e = $seite('zzz-nt-e2');
$version($e, 1, $t0, 'zzz-nt-e1');
$version($e, 2, $tIn, 'zzz-nt-e2');
$tester->execute(['--seit' => $seit, '--seite' => [(string) $e], '--ohne' => [(string) $e], '--schreiben' => true]);
ok([] === $liste($e), 'ausgenommene Seite bleibt unverändert', json_encode($liste($e)));

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail > 0 ? 1 : 0);
