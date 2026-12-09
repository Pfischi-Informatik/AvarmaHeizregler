<?php
// Offline-Test Tieflauf-Fuehrung und Taupunktschutz: php -d zend.assertions=1 -d assert.exception=1 .test/control.php
class IPSModule {
    public $InstanceID = 1; public $attr = [];
    public $props = ['TrackMaxAbove' => 2.0, 'DewMargin' => 2.0, 'CoolTarget' => 18];
    function ReadPropertyFloat($n) { return $this->props[$n]; }
    function ReadPropertyInteger($n) { return $this->props[$n]; }
}
require __DIR__ . '/../AvarmaHeizregler/module.php';
$m = new AvarmaHeizregler();
$c = Closure::bind(function ($fn, ...$a) { return $this->$fn(...$a); }, $m, AvarmaHeizregler::class);

// Heizen, Ziel-Vorlauf 32
assert($c('trackStep', false, 25.0, 30, 32.0, false)[0] === 32);          // aus: Sollwert auf Ziel
assert($c('trackStep', true, 28.4, 32, 32.0, false)[0] === 28);           // laeuft: knapp unter Vorlauf -> gedrosselt
assert($c('trackStep', true, 31.95, 31, 32.0, false)[0] === 32);          // Vorlauf erreicht naechstes Grad -> mitziehen
assert($c('trackStep', true, 34.2, 33, 32.0, false)[0] === 34);           // bis Ziel + 2 K
[$n, $why] = $c('trackStep', true, 35.0, 34, 32.0, false);                // darueber: nicht weiter anheben, WP darf abschalten
assert($n === 34 && str_contains($why, 'Obergrenze'));
assert($c('trackStep', true, 26.0, 26, 32.0, true)[0] === 32);            // Leistung frei

// Taupunkt (Magnus): 25 °C / 60 % -> ca. 16.7 °C, 21 °C / 44 % -> ca. 8.3 °C
assert(abs($c('dewPoint', 25.0, 60.0) - 16.69) < 0.1);
assert(abs($c('dewPoint', 21.0, 44.0) - 8.33) < 0.1);

// Kuehlen
assert($c('coolSetpoint', null, 18.0, 20.0, true)[0] === 25);                       // kein Fuehler -> gesperrt
assert($c('coolSetpoint', 12.0, 18.0, 20.0, true)[0] === 18);                       // Wunsch 18 liegt ueber 12 + 2
assert($c('coolSetpoint', 16.7, 20.0, 22.0, true)[0] === 19);                       // schwuel: ceil(16.7 + 2)
assert($c('coolSetpoint', 16.7, 17.5, 21.0, true)[0] === 25);                       // Wasser 17.5 < Taupunkt + 1 -> gesperrt
assert($c('coolSetpoint', 16.7, 17.5, 21.0, false)[0] === 19);                      // Verdichter aus: nur Untergrenze
assert($c('coolSetpoint', 24.0, 26.0, 26.0, false)[0] === 25);                      // Untergrenze ueber 25 -> 25
echo "ok\n";
