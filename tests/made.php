<?php

// What several tests need: archives, also wicked ones, a mod, and the settings file of a mod.
declare(strict_types=1);

/** @param array<string, string> $files */
function archive(array $files, ?callable $more = null): string
{
    $path = tempnam('/tmp', 'valh');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $text) {
        $zip->addFromString((string) $name, $text);
    }
    $more && $more($zip);
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** @param list<string> $needs */
function manifest(string $name, string $version, array $needs = []): string
{
    return "\u{feff}".json_encode(['name' => $name, 'version_number' => $version, 'website_url' => '', 'description' => "What $name does <b>", 'dependencies' => $needs]);
}

function loader(string $version = '5.4.2333'): string
{
    $in = 'BepInExPack_Valheim';

    return archive(['manifest.json' => manifest('BepInExPack_Valheim', $version), 'README.md' => 'x', "$in/BepInEx/core/BepInEx.dll" => "core $version", "$in/BepInEx/core/BepInEx.Preloader.dll" => "pre $version", "$in/BepInEx/config/BepInEx.cfg" => "[Logging]\nenabled = true\n", "$in/doorstop_libs/libdoorstop_x64.so" => 'so', "$in/winhttp.dll" => 'w', "$in/start_server_bepinex.sh" => 'sh']);
}

const CFG = "## Settings file was created by plugin Alpha v1.0.0\r\n## Plugin GUID: made.up.alpha\r\n\r\n[General]\r\n\r\n## Whether it does anything\r\n## at all.\r\n# Setting type: Boolean\r\n# Default value: true\r\nEnabled = true\r\n\r\n# Setting type: Single\r\n# Default value: 1.5\r\n# Acceptable value range: From 0 to 10\r\nFactor = 2\r\n\r\n"
    ."# Setting type: Mode\r\n# Default value: Soft\r\n# Acceptable values: Soft, Loud\r\nMode = Soft\r\n\r\n[Net]\r\n\r\n# Setting type: String\r\n# Default value: \r\nWebhookUrl = hidden=word\r\n\r\n# Setting type: Int32\r\n# Default value: 5\r\nCount = 5\r\n\r\n# Setting type: Flags\r\n# Default value: A\r\n# Acceptable values: A, B, C\r\n# Multiple values can be set at the same time by separating them with , (e.g. Debug, Warning)\r\nSome = A, B\r\n";
