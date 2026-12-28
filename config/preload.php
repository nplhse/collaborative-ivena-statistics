<?php

declare(strict_types=1);

// Only used when production enables OPcache preloading (opcache.preload); loads every preload file of the
// compiled prod container (#2578).
foreach (glob(__DIR__.'/../var/cache/prod/*.preload.php') ?: [] as $file) {
    require $file;
}
