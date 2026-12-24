<?php

use Illuminate\Support\Facades\File;

$modules = array_map(basename(...), glob(__DIR__.'/../../app/Modules/*', GLOB_ONLYDIR) ?: []);

foreach ($modules as $module) {
    foreach (array_diff($modules, [$module]) as $other) {
        arch("{$module} uses {$other} only through its contracts")
            ->expect("App\\Modules\\{$module}")
            ->not->toUse("App\\Modules\\{$other}")
            ->ignoring("App\\Modules\\{$other}\\Contracts");
    }
}

it('keeps no state in statics or singletons, which outlive a request', function () {
    // Filled once, while the application boots.
    $allowed = ['TenantEventHandlers::class'];
    $found = [];

    foreach (File::allFiles(app_path()) as $file) {
        preg_match_all('/\bstatic\s+(?:\??[\w\\\\|]+\s+)?\$\w+|->(?:singleton|instance)\(\s*([\w\\\\:]+)/', $file->getContents(), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if (! in_array($match[1] ?? '', $allowed, true)) {
                $found[] = "{$file->getRelativePathname()}: {$match[0]}";
            }
        }
    }

    expect($found)->toBe([]);
});
