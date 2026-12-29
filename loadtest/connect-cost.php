<?php
// What opening a database connection costs, compared with reusing one.
// Run by connect-cost.sh, inside the app container.
$dsn = 'pgsql:host=db;dbname=app_loadtest';
$n = 500;
$cpu = function (): float { $u = getrusage(); return ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) * 1000 + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1000; };
foreach (['new connection for each query' => true, 'one connection for all queries' => false] as $label => $reconnect) {
    $shared = $reconnect ? null : new PDO($dsn, 'app', 'app');
    $c = $cpu(); $t = hrtime(true);
    for ($i = 0; $i < $n; ++$i) {
        $db = $shared ?? new PDO($dsn, 'app', 'app');
        $db->query('SELECT 1')->fetch();
        $db = null;
    }
    printf("%s: %.2f ms elapsed, %.2f ms PHP CPU, each\n", $label, (hrtime(true) - $t) / 1e6 / $n, ($cpu() - $c) / $n);
}
