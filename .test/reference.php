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
    public $buf = [];
    function SetBuffer($n, $v) { $this->buf[$n] = $v; }
    function GetBuffer($n) { return $this->buf[$n] ?? ''; }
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

// Sollstand bearbeiten (Tabelle im Formular)
assert(intval('0x2004', 16) === 0x2004);
ob_start(); $m->SetReferenceValue(0x2004, '7,5'); $out = ob_get_clean();
assert(json_decode($m->attr['Reference'], true)[0x2004] === 75, $out);
assert($m->vals['ParamAlert'] === true && str_contains($m->vals['ParamDiff'], 'P06 A/C Hysterese: soll 7.5, ist 8'));
ob_start(); $m->SetReferenceValue(0x2004, 'abc'); $m->SetReferenceValue(0x9999, '1'); ob_end_clean();
assert(json_decode($m->attr['Reference'], true)[0x2004] === 75);
$rows = $c('referenceRows');
$r6 = array_values(array_filter($rows, fn($r) => $r['Register'] === '0x2004'))[0];
assert($r6['Soll'] === '7.5' && $r6['Ist'] === '8' && $r6['Status'] === 'abweichend' && isset($r6['rowColor']));
assert($c('regValue', 0x203A, 60) === '600');                 // P60: Teiler 0.1
ob_start(); $m->attr['Reference'] = json_encode(json_decode($m->attr['Reference'], true) + [0x203A => 60]); $m->SetReferenceValue(0x203A, '700'); ob_end_clean();
assert(json_decode($m->attr['Reference'], true)[0x203A] === 70);
// Sollstand speichern: bei Abweichung nicht ueberschreiben (Fall 2026-12-08: Tabelle P45=50, WP noch 60)
$m->attr['Reference'] = json_encode([0x1002 => 34, 0x202B => 50]);
$out = $c('saveReferenceFrom', [0x1002 => 34, 0x202B => 60], false);
assert(str_contains($out, 'Nicht gespeichert') && str_contains($out, 'P45 Verdichter Maximalfrequenz: Sollstand 50, WP 60'), $out);
assert(json_decode($m->attr['Reference'], true)[0x202B] === 50);
$out = $c('saveReferenceFrom', [0x1002 => 34, 0x202B => 60], true);        // bewusst uebernehmen
assert(str_contains($out, 'Sollstand gespeichert') && json_decode($m->attr['Reference'], true)[0x202B] === 60);
$m->attr['Reference'] = '{}';                                               // erster Sollstand
assert(str_contains($c('saveReferenceFrom', [0x1002 => 34], false), 'Sollstand gespeichert'));
echo "ok\n";
