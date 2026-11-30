<?php
// Structural checks for the change-panel-password button. Smarty is not available
// here, so these are string/order checks on the template and language files.

function check($name, $actual, $expected)
{
    if ($actual === $expected) {
        echo "PASS: $name\n";
        return;
    }
    echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    exit(1);
}

// Conditions of every {if ...} block that encloses $offset.
function enclosingIfs($src, $offset)
{
    preg_match_all('/\{if\b[^}]*\}|\{\/if\}/', $src, $m, PREG_OFFSET_CAPTURE);
    $stack = [];
    foreach ($m[0] as [$token, $pos]) {
        if ($pos >= $offset) {
            break;
        }
        if ($token === '{/if}') {
            array_pop($stack);
        } else {
            $stack[] = $token;
        }
    }
    return $stack;
}

function insideGuard($src, $needle)
{
    $pos = strpos($src, $needle);
    if ($pos === false) {
        return false;
    }
    foreach (enclosingIfs($src, $pos) as $condition) {
        if (str_contains($condition, '$allowPanelPasswordChange')) {
            return true;
        }
    }
    return false;
}

$root = __DIR__ . '/../pterosync/';
$tpl = file_get_contents($root . 'templates/overview.tpl');
$english = file_get_contents($root . 'lang/english.php');
$module = file_get_contents($root . 'pterosync.php');

$button = 'data-target="#changePanelPassword"';
$gotoPanel = '{$LANG.GOTO_PANEL}';

check('exactly one change password button', substr_count($tpl, $button), 1);
check('button comes before the go to panel link', strpos($tpl, $button) < strpos($tpl, $gotoPanel), true);
check('button is inside the allowPanelPasswordChange guard', insideGuard($tpl, $button), true);
check('modal is inside the allowPanelPasswordChange guard', insideGuard($tpl, 'id="changePanelPassword"'), true);
check('panel username is escaped in the template', str_contains($tpl, '{$panelUsername|escape'), true);
check('panel email is escaped in the template', str_contains($tpl, '{$panelEmail|escape'), true);
check('username label defined', str_contains($english, '"PANEL_PASSWORD_USERNAME"'), true);
check('email label defined', str_contains($english, '"PANEL_PASSWORD_EMAIL"'), true);

preg_match('/"PANEL_PASSWORD_INFORMATION"\s*=>\s*"([^"]*)"/', $english, $info);
check('information text mentions billing password', str_contains($info[1] ?? '', 'billing password'), true);
check('information text never says WHMCS', stripos($info[1] ?? '', 'whmcs') === false, true);

check('panelUsername passed with empty fallback', str_contains($module, "'panelUsername' => \$userAttributes['username'] ?? ''"), true);
check('panelEmail passed with empty fallback', str_contains($module, "'panelEmail' => \$userAttributes['email'] ?? ''"), true);
