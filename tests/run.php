<?php
/**
 * Lance tous les tests AeroFTP : php tests/run.php [nom…]
 * Chaque fichier tourne dans son propre processus, en parallèle.
 */
declare(strict_types=1);

$tous = array_values(array_filter(
    array_map(fn($f) => basename($f, '.php'), glob(__DIR__ . '/*.php')),
    fn($n) => !in_array($n, ['run', 'lib', 'serveurs'], true)
));
$choix = array_slice($argv, 1) ?: $tous;
if ($inconnus = array_diff($choix, $tous)) {
    fwrite(STDERR, 'Test inconnu : ' . implode(', ', $inconnus) . '. Disponibles : ' . implode(', ', $tous) . "\n");
    exit(2);
}
$procs = [];
foreach ($choix as $n) {
    $sortie = tmpfile();
    $procs[$n] = [proc_open([PHP_BINARY, __DIR__ . "/$n.php"], [1 => $sortie, 2 => $sortie], $pipes), $sortie];
}
$total = [0, 0, 0];
$echec = false;
foreach ($procs as $n => [$p, $sortie]) {
    $code = proc_close($p);
    rewind($sortie);
    $texte = (string) stream_get_contents($sortie);
    echo "\n── $n\n" . preg_replace('/^@@ .*\n/m', '', $texte);
    if (preg_match('/^@@ (\d+) (\d+) (\d+)$/m', $texte, $m)) {
        foreach ([0, 1, 2] as $i) {
            $total[$i] += (int) $m[$i + 1];
        }
    } else {
        echo "  ✘ $n s'est arrêté avant la fin (code $code)\n";
        $total[1]++;
    }
    $echec = $echec || $code !== 0;
}
echo "\n{$total[0]} réussi(s), {$total[1]} échec(s), {$total[2]} ignoré(s)\n";
exit($echec || $total[1] > 0 ? 1 : 0);
