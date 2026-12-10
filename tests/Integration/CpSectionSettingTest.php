<?php

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('keeps the Access Back In Stock permission when the control panel section is hidden', function() {
    // The setting has to be off before the plugin loads, so a separate process boots Craft with it set in the config file.
    $configFile = Craft::$app->getPath()->getConfigPath() . '/craft-commerce-back-in-stock.php';
    expect(file_exists($configFile))->toBeFalse();
    $probe = tempnam(sys_get_temp_dir(), 'bis-cp-section') . '.php';
    file_put_contents($probe, '<?php
require ' . var_export(dirname(__DIR__) . '/runtime/bootstrap.php', true) . ';
$app = require CRAFT_VENDOR_PATH . "/craftcms/cms/bootstrap/console.php";
$app->edition = \\craft\\enums\\CmsEdition::Pro;
$collect = function(array $permissions) use (&$collect): array {
    $names = [];

    foreach ($permissions as $name => $permission) {
        $names[] = $name;
        array_push($names, ...$collect($permission["nested"] ?? []));
    }

    return $names;
};
$names = [];

foreach ($app->getUserPermissions()->getAllPermissions() as $group) {
    array_push($names, ...$collect($group["permissions"]));
}

$plugin = $app->getPlugins()->getPlugin("craft-commerce-back-in-stock");
echo json_encode(["permission" => in_array("accessPlugin-craft-commerce-back-in-stock", $names, true), "nav" => $plugin->getCpNavItem()]);
');
    file_put_contents($configFile, "<?php\n\nreturn ['hasCpSection' => false];\n");

    try {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1');
    } finally {
        unlink($configFile);
        unlink($probe);
    }

    expect(json_decode((string)$output, true))->toBe(['permission' => true, 'nav' => null]);
});
