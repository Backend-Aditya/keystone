<?php

$modules = array_map(basename(...), glob(__DIR__.'/../../app/Modules/*', GLOB_ONLYDIR) ?: []);

foreach ($modules as $module) {
    foreach (array_diff($modules, [$module]) as $other) {
        arch("{$module} uses {$other} only through its contracts")
            ->expect("App\\Modules\\{$module}")
            ->not->toUse("App\\Modules\\{$other}")
            ->ignoring("App\\Modules\\{$other}\\Contracts");
    }
}
