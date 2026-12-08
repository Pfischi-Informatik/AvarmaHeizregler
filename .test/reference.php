<?php
// Offline-Test Sollstand-Vergleich: php -d zend.assertions=1 -d assert.exception=1 .test/reference.php
class IPSModule {
    public $InstanceID = 1; public $vals = []; public $attr = []; public $props = ['EnableParamCheck' => true, 'NotifyID' => 0]; public $log = [];
    function SetValue($i, $v) { $this->vals[$i] = $v; }
    function GetValue($i) { return $this->vals[$i] ?? null; }
    function ReadAttributeString($n) { return $this->attr[$n] ?? '{}'; }
    function WriteAttributeString($n, $v) { $this->attr[$n] = $v; }
    function ReadPropertyBoolean($n) { return $this->props[$n]; }
    function ReadPropertyInteger($n) { return $this->props[$n]; }
    function LogMessage($m, $l) { $this->log[] = $m; }
}
const KL_MESSAGE = 10206; const KL_ERROR = 10208; const KL_WARNING = 10204;
require __DIR__ . '/../AvarmaHeizregler/module.php';
$m = new AvarmaHeizregler();
$call = function ($fn, ...$a) { return $this->$fn(...$a); };
$c = Closure::bind($call, $m, AvarmaHeizregler::class);

$ref = [0x1000 => 1, 0x1002 => 34, 0x2004 => 80, 0x202B => 60, 0x2009 => (-5) & 0xFFFF];
$m->attr['Reference'] = json_encode($ref);
$m->vals['ParamDiff'] = 'keine';

$c('checkReference', $ref);                               // gleich -> keine Meldung
assert($m->log === [] && $m->vals['ParamDiff'] === 'keine');

$is = [0x1000 => 0, 0x1002 => 45, 0x2004 => 50, 0x202B => 60, 0x2009 => (-5) & 0xFFFF, 0x2055 => 1];
$c('checkReference', $is);
assert($m->vals['ParamAlert'] === true);
assert(str_contains($m->vals['ParamDiff'], 'WP Ein/Aus: soll 1, ist 0'));
assert(str_contains($m->vals['ParamDiff'], 'P06 A/C Hysterese: soll 8, ist 5'));
assert(!str_contains($m->vals['ParamDiff'], 'P45') && count($m->log) === 1);
$c('checkReference', $is);                                // unveraendert -> nicht nochmal melden
assert(count($m->log) === 1);

$c('referenceUpdate', [0x1002 => 45, 0x3000 => 9]);       // eigener Schreibzugriff; fremdes Register ignorieren
assert(json_decode($m->attr['Reference'], true)[0x1002] === 45 && !isset(json_decode($m->attr['Reference'], true)[0x3000]));
assert($c('regValue', 0x2009, (-5) & 0xFFFF) === '-5');

$c('checkReference', array_replace($ref, [0x1002 => 45]));             // wieder alles gut
assert($m->vals['ParamAlert'] === false && $m->vals['ParamDiff'] === 'keine');
echo "ok\n";
