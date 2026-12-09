<?php

declare(strict_types=1);

/**
 * Hofman Avarma - Modbus TCP + Heizregler (ersetzt avarma_modbus.php)
 *
 * Funktionen (per Checkbox in der Instanzkonfiguration):
 *   - Betriebswerte zyklisch lesen (immer, sobald "Abfrage aktiv")
 *   - Systemparameter P00-P115 lesen (eigenes, langsameres Intervall)
 *   - Erweiterte Parameter P116-P136 lesen
 *   - Parameter schreiben (nur freigegebene, mit Bereichsprüfung)
 *   - Heizregler: Sollwertführung P02 nach Rücklauf-Kennlinie, Absenkbremse,
 *     Taktsperre, Heizgrenze
 *
 * Schreiben: Eine Änderung wird sofort angezeigt und nach "WriteDelay"
 * Sekunden ab der LETZTEN Änderung in einem Durchgang geschrieben. Danach
 * wird zurückgelesen und eine Abweichung ins Log geschrieben.
 *
 * Es gibt pro Instanz genau eine TCP-Verbindung gleichzeitig (Semaphore).
 * Das alte Skript darf parallel NICHT mehr zyklisch laufen.
 *
 * Adressen sind Drahtadressen (nullbasiert): Symcon-/Doku-Spalte "Decimal+1"
 * minus 1, z.B. P58 = 8249 -> 0x2038.
 */
class AvarmaHeizregler extends IPSModule
{
    // [Ident, Name, Adresse, Faktor, Profil, signed]
    private const SENSORS = [
        ['C31_BetriebsStatus', 'Betriebsstatus (Bitfeld)',    0x1102, 1,    '',               false],
        ['C36_AusgangsStatus', 'Ausgangsstatus (Bitfeld)',    0x1103, 1,    '',               false],
        ['C29_EingangsStatus', 'Eingangsstatus (Bitfeld)',    0x1104, 1,    '',               false],
        ['C00_Coil',           'Lamellentemperatur',          0x1106, 0.1,  'AVARMA.Temp',    true],
        ['C01_Discharge',      'Druckgastemperatur',          0x1107, 0.1,  'AVARMA.Temp',    true],
        ['C02_Ambient',        'Aussentemperatur',            0x1108, 0.1,  'AVARMA.Temp',    true],
        ['C03_Suction',        'Ansaugtemperatur',            0x1109, 0.1,  'AVARMA.Temp',    true],
        ['C04_EVI_In',         'EVI Eintritt',                0x110A, 0.1,  'AVARMA.Temp',    true],
        ['C05_EVI_Out',        'EVI Austritt',                0x110B, 0.1,  'AVARMA.Temp',    true],
        ['C06_Liquid',         'Kaeltemittel fluessig',       0x110C, 0.1,  'AVARMA.Temp',    true],
        ['C07_WaterIn',        'Wasser Eintritt (Ruecklauf)', 0x110D, 0.1,  'AVARMA.Temp',    true],
        ['C08_WaterOut',       'Wasser Austritt (Vorlauf)',   0x110E, 0.1,  'AVARMA.Temp',    true],
        ['C09_DHW',            'Trinkwasserspeicher',         0x110F, 0.1,  'AVARMA.Temp',    true],
        ['C10_Flow',           'Wasserdurchfluss',            0x1110, 0.1,  'AVARMA.Flow',    false],
        ['C11_DeltaT',         'Spreizung Hauptkreis',        0x1111, 0.1,  'AVARMA.Temp',    true],
        ['C12_DeltaT_EVI',     'Spreizung EVI-Kreis',         0x1112, 0.1,  'AVARMA.Temp',    true],
        ['C13_HighPressure',   'Hochdruck',                   0x1113, 0.01, 'AVARMA.Press',   false],
        ['C14_LowPressure',    'Niederdruck',                 0x1114, 0.01, 'AVARMA.Press',   false],
        ['C15_CompFreq',       'Verdichterfrequenz',          0x1115, 1,    'AVARMA.Freq',    false],
        ['C16_Fan1',           'Ventilator 1 Drehzahl',       0x1116, 1,    'AVARMA.Rpm',     false],
        ['C17_Fan2',           'Ventilator 2 Drehzahl',       0x1117, 1,    'AVARMA.Rpm',     false],
        ['C20_CompFreqTarget', 'Verdichter Zielfrequenz',     0x111A, 1,    'AVARMA.Freq',    false],
        ['C21_CompCurrent',    'Verdichterstrom',             0x111B, 0.1,  'AVARMA.Amp',     false],
        ['C22_IPM',            'IPM-Temperatur',              0x111C, 1,    'AVARMA.TempInt', true],
        ['C23_VoltAC',         'Netzspannung AC',             0x111D, 1,    'AVARMA.VoltInt', false],
        ['C24_VoltDC',         'Zwischenkreis DC',            0x111E, 1,    'AVARMA.VoltInt', false],
        ['C25_T6',             'Sensor T6',                   0x111F, 0.1,  'AVARMA.Temp',    true],
        ['C26_RoomTemp',       'Raumtemperatur (T2)',         0x1120, 0.1,  'AVARMA.Temp',    true],
        ['C27_Evaporator',     'Verdampfertemperatur',        0x1121, 0.1,  'AVARMA.Temp',    true],
        ['C28_Condenser',      'Verfluessigertemperatur',     0x1122, 0.1,  'AVARMA.Temp',    true],
        ['R4387_FreqLimit',    'Frequenzbegrenzung (Grund)',  0x1123, 1,    '',               false],
        ['R4388_SollWW_Heiz',  'Berechnete Solltemp. WW/Heizen', 0x1124, 0.1, 'AVARMA.Temp',  true],
        ['R4389_SollKuehl',    'Berechnete Solltemp. Kuehlen',   0x1125, 0.1, 'AVARMA.Temp',  true],
    ];

    private const STATS = [
        ['S4611_PumpSpeed',   'C1 Pumpendrehzahl', 0x1203, 1, 'AVARMA.Percent', false],
        ['S4612_RunningMode', 'Running Mode',      0x1204, 1, 'AVARMA.RunMode', false],
    ];

    // [Ident, Name, Adresse, Profil, Min, Max] - Min null = nur lesen
    private const SETPOINTS = [
        ['P00_OnOff',   'WP Ein/Aus',           0x1000, 'AVARMA.OnOff',   0,    1],
        ['P02_HeatSet', 'Sollwert Heizen',      0x1002, 'AVARMA.HeatSet', 10,   75],
        ['P03_CoolSet', 'Sollwert Kuehlen',     0x1003, 'AVARMA.CoolSet', 7,    25],
        ['P04_DHWSet',  'Sollwert Trinkwasser', 0x1004, 'AVARMA.HeatSet', 10,   75],
        ['P05_RoomSet', 'Sollwert Raum',        0x1005, 'AVARMA.TempInt', null, null],
    ];

    // UI-Wert => [Bezeichnung, Bits 0x1001, P19/OTC]
    private const MODES = [
        1  => ['Trinkwasser',           1, 0],
        2  => ['Heizen',                2, 0],
        3  => ['Trinkwasser + Heizen',  3, 0],
        4  => ['Kuehlen',               4, 0],
        5  => ['Trinkwasser + Kuehlen', 5, 0],
        12 => ['OTC',                   2, 1],
        13 => ['Trinkwasser + OTC',     3, 1],
    ];

    // OTC-Modus => gleichwertiger Modus mit fester Sollwertvorgabe (fuer die Modul-Steuerung)
    private const OTC_TO_HEAT = [12 => 2, 13 => 3];

    private const REG_ONOFF = 0x1000;
    private const REG_MODE  = 0x1001;
    private const REG_P01   = 0x2001;
    private const REG_P19   = 0x2011;
    private const REG_P67   = 0x2041;

    /**
     * Systemparameter: [Nr, Offset ab 0x2000, Teiler, Bezeichnung, Min, Max]
     * Wert = Rohwert / Teiler. Min/Max in Anzeigeeinheit laut Registerdoku.
     * Min null = nur lesen (Schutzfunktionen, Regelbeiwerte, Ueberhitzung,
     * Modus-Register - die laufen ueber "Betriebsmodus").
     */
    private const PARAMS = [
        [ 1, 0x01, 1,   'Funktionsauswahl 2',                     null, null],
        [ 6, 0x04, 10,  'A/C Hysterese',                          1,    15],
        [ 7, 0x05, 10,  'WW Hysterese',                           1,    15],
        [ 8, 0x06, 10,  'OTC Maximaltemperatur',                  35,   75],
        [ 9, 0x07, 10,  'OTC Kurvenverschiebung',                 -10,  10],
        [10, 0x08, 1,   'Sterilisation Intervall (Tage)',         1,    99],
        [11, 0x09, 1,   'Sterilisation Startzeit',                0,    23],
        [12, 0x0A, 1,   'Sterilisation Laufzeit',                 5,    99],
        [13, 0x0B, 10,  'Sterilisation Temperatur',               50,   70],
        [14, 0x0C, 1,   'Sterilisation Modus',                    0,    2],
        [15, 0x0D, 1,   'Nachtmodus Start',                       0,    23],
        [16, 0x0E, 1,   'Nachtmodus Ende',                        0,    23],
        [17, 0x0F, 1,   'Nachtmodus aktiv',                       0,    1],
        [18, 0x10, 1,   'WW Zusatzheizung Funktion',              0,    1],
        [19, 0x11, 1,   'OTC Heizen aktiv',                       null, null],
        [20, 0x12, 1,   'Pumpen-Betriebsmodus',                   0,    2],
        [21, 0x13, 1,   'Pumpe Frostschutzzeit',                  5,    50],
        [22, 0x14, 10,  'E2 Start Aussentemperatur',              -30,  20],
        [23, 0x15, 10,  'E1 Start Aussentemperatur',              -30,  20],
        [24, 0x16, 10,  'E1/E2 Stopp Hysterese',                  1,    15],
        [25, 0x17, 10,  'A/C Frostschutztemperatur',              -15,  5],
        [26, 0x18, 1,   'Abtau Intervallfaktor',                  0,    4],
        [27, 0x19, 1,   'Abtauzyklus',                            15,   99],
        [28, 0x1A, 1,   'Abtaumodus',                             0,    1],
        [29, 0x1B, 10,  'Abtaustart Lamellentemperatur',          -8,   5],
        [30, 0x1C, 10,  'Abtauende Lamellentemperatur',           5,    30],
        [31, 0x1D, 1,   'Abtau Maximaldauer',                     2,    20],
        [32, 0x1E, 1,   'Hauptventil Regelart',                   null, null],
        [33, 0x1F, 1,   'Hauptventil manuell Heizen',             null, null],
        [34, 0x20, 1,   'Hauptventil manuell Kuehlen',            null, null],
        [35, 0x21, 10,  'WW Verdichter Obergrenze Wassertemp.',   0,    70],
        [36, 0x22, 1,   'Intervall Verdichter/E1 Start',          null, null],
        [37, 0x23, 10,  'Luefterdrehzahl Heizen',                 2,    15],
        [38, 0x24, 10,  'Luefterdrehzahl Kuehlen',                3,    18],
        [39, 0x25, 1,   'Verdichtermodell',                       null, null],
        [40, 0x26, 1,   'Funktion Festfrequenz',                  null, null],
        [41, 0x27, 1,   'Oelrueckfuehrungsfrequenz',              10,   100],
        [42, 0x28, 10,  'Strom Frequenzanhebung gesperrt',        null, null],
        [43, 0x29, 10,  'Strom Frequenzabsenkung',                null, null],
        [44, 0x2A, 10,  'Strom Verdichter-Abschaltung',           null, null],
        [45, 0x2B, 1,   'Verdichter Maximalfrequenz',             50,   120],
        [46, 0x2C, 1,   'Verdichter Mindestfrequenz',             0,    90],
        [47, 0x2D, 1,   'Verdichter Abtaufrequenz',               30,   90],
        [48, 0x2E, 1,   'WW Maximalfrequenz (Prozent 2-10)',      2,    10],
        [49, 0x2F, 10,  'Ueberhitzung Proportionalbeiwert',       null, null],
        [50, 0x30, 1,   'Ueberhitzung Differenzialbeiwert',       null, null],
        [51, 0x31, 10,  'HD Frequenzanhebung gesperrt',           null, null],
        [52, 0x32, 10,  'HD Sperre aufgehoben',                   null, null],
        [53, 0x33, 10,  'Hochdruck Schutzpunkt',                  null, null],
        [54, 0x34, 10,  'Niederdruck Schutzpunkt',                null, null],
        [55, 0x35, 10,  'HD Schutz Hysterese',                    null, null],
        [56, 0x36, 100, 'ND Schutz Hysterese',                    null, null],
        [57, 0x37, 1,   'Druckgas Schutztemperatur',              null, null],
        [58, 0x38, 10,  'C1 Pumpe Regel-Spreizung',               3,    8],
        [59, 0x39, 1,   'PWM-Pumpe Mindestdrehzahl (x10 %)',      2,    8],
        [60, 0x3A, 0.1, 'DC-Luefter Maximaldrehzahl',             500,  1500],
        [61, 0x3B, 1,   'Mindestdurchfluss',                      3,    80],
        [62, 0x3C, 1,   'A/C Funktionsauswahl',                   0,    2],
        [63, 0x3D, 1,   'WW Funktionsauswahl',                    0,    1],
        [64, 0x3E, 1,   'EEV Mindestoeffnung',                    null, null],
        [65, 0x3F, 1,   'Pumpe C2 Funktion',                      null, null],
        [66, 0x40, 1,   'Wasserquelle Kuehloption',               null, null],
        [67, 0x41, 1,   'Raumthermostat',                         0,    1],
        [68, 0x42, 1,   'Typ Stroemungswaechter',                 null, null],
        [69, 0x43, 1,   'Luefertyp',                              null, null],
        [70, 0x44, 1,   'Netzausfall-Speicher',                   0,    1],
        [71, 0x45, 1,   'DC-Luefter Drehzahlregelung',            null, null],
        [72, 0x46, 10,  'DC-Luefter Handdrehzahl',                null, null],
        [73, 0x47, 1,   'Drucksensor aktiv',                      null, null],
        [74, 0x48, 1,   'EVI-Ventil Regelart',                    null, null],
        [75, 0x49, 1,   'EVI-Ventil Startoeffnung Heizen',        null, null],
        [76, 0x4A, 1,   'EVI-Ventil Startoeffnung Kuehlen',       null, null],
        [77, 0x4B, 10,  'EVI Ueberhitzung Heizen',                null, null],
        [78, 0x4C, 10,  'EVI Ueberhitzung Kuehlen',               null, null],
        [79, 0x4D, 1,   'WLAN Uploadzyklus',                      null, null],
        [80, 0x4E, 10,  'Beiwert Mindestlauffrequenz',            0,    10],
        [81, 0x4F, 1,   'E1/E2 Funktionsmodus',                   null, null],
        [82, 0x50, 10,  'Zweite Waermequelle Starttemperatur',    -30,  20],
        [83, 0x51, 1,   'WW Zirkulationspumpe Modus',             0,    3],
        [84, 0x52, 10,  'WW Zirkulationspumpe Spreizung',         4,    20],
        [85, 0x53, 10,  'Abtauen Aussentemperatur',               0,    20],
        [86, 0x54, 10,  'Abtauen Delta Umgebung/Lamelle',         0,    20],
        [87, 0x55, 1,   'Werkseinstellungen zuruecksetzen',       null, null],
        [88, 0x56, 1,   'Pumpe C3 Funktion',                      null, null],
        [89, 0x57, 10,  'Sauggasueberhitzung Proportionalbeiwert', null, null],
        [90, 0x58, 1,   'Sauggasueberhitzung Differenzialbeiwert', null, null],
        [91, 0x59, 10,  'Abtauen Delta Umgebung/Lamelle 2',       0,    20],
        [92, 0x5A, 10,  'Zielueberhitzung Heizen 1',              null, null],
        [93, 0x5B, 10,  'Zielueberhitzung Heizen 2',              null, null],
        [94, 0x5C, 10,  'Zielueberhitzung Heizen 3',              null, null],
        [95, 0x5D, 10,  'Zielueberhitzung Kuehlen',               null, null],
        [96, 0x5E, 10,  'Zielueberhitzung Heizen 4',              null, null],
        [97, 0x5F, 1,   'Parameter 96',                           null, null],
        [98, 0x60, 1,   'Signalinvertierung Ventil G1',           null, null],
        [99, 0x61, 1,   'Signalinvertierung Ventil G2',           null, null],
        [100, 0x62, 1,  'Signalinvertierung Ventil G3',           null, null],
        [101, 0x63, 1,  'EEV Schritte beim Abtauen',              null, null],
        [102, 0x64, 10, 'Schutzwert Spreizung Ein-/Austritt',     8,    20],
        [103, 0x65, 1,  'EEV Startoeffnung Haltezeit',            null, null],
        [104, 0x66, 1,  'Startfrequenz Leistungsberechnung',      20,   60],
        [105, 0x02, 1,  'Verdichter Plateaufrequenz',             20,   60],
        [106, 0x03, 1,  'Verdichter Plateau Verzoegerung',        0,    300],
        [107, 0x67, 1,  'PRt Berechnungsvolumen',                 1,    100],
        [108, 0x68, 1,  'RS485 Adresse',                          null, null],
        [109, 0x69, 1,  'Druckgas Grenzwert 1',                   null, null],
        [110, 0x6A, 1,  'Druckgas Grenzwert 2',                   null, null],
        [111, 0x6B, 1,  'Druckgas Grenzwert 3',                   null, null],
        [112, 0x6C, 1,  'EEV Korrektur bei hoher Druckgastemp.',  null, null],
        [113, 0x6D, 1,  'EEV Korrekturzeit bei hoher Druckgastemp.', null, null],
        [114, 0x6E, 1,  'Frequenzreduktion nach Sollwert',        0,    60],
        [115, 0x6F, 1,  'Schutzwert Austrittstemperatur zu hoch', 70,   90],
    ];

    // Erweiterte Parameter 0x2070-0x2086 (Bereiche nicht dokumentiert -> nur lesen)
    private const PARAMS_EXT = [
        [116, 0x70, 1, 'Elektro-Zusatzheizung Berechnung',  null, null],
        [117, 0x71, 1, 'E0 Heizleistung',                   null, null],
        [118, 0x72, 1, 'E1 Heizleistung',                   null, null],
        [119, 0x73, 1, 'E2 Heizleistung',                   null, null],
        [121, 0x77, 1, 'PV-Aktivierung',                    null, null],
        [122, 0x78, 1, 'Estrichtrocknung',                  null, null],
        [123, 0x79, 1, 'Estrich Periode 1',                 null, null],
        [124, 0x7A, 1, 'Estrich Periode 1 Starttemp.',      null, null],
        [125, 0x7B, 1, 'Estrich Periode 1 Endtemp.',        null, null],
        [126, 0x7C, 1, 'Estrich Periode 2',                 null, null],
        [127, 0x7D, 1, 'Estrich Periode 2 Starttemp.',      null, null],
        [128, 0x7E, 1, 'Estrich Periode 2 Endtemp.',        null, null],
        [129, 0x7F, 1, 'Estrich Periode 3',                 null, null],
        [130, 0x80, 1, 'Estrich Periode 3 Starttemp.',      null, null],
        [131, 0x81, 1, 'Estrich Periode 3 Endtemp.',        null, null],
        [132, 0x82, 1, 'Estrich Periode 4',                 null, null],
        [133, 0x83, 1, 'Estrich Periode 4 Starttemp.',      null, null],
        [134, 0x84, 1, 'Estrich Periode 4 Endtemp.',        null, null],
        [135, 0x85, 1, 'OTC Heizgrenze',                    null, null],
        [136, 0x86, 1, 'OTC Wiedereinschalttemperatur',     null, null],
    ];

    private const RM_DHW  = 1;
    private const RM_HEAT = 2;
    private const RM_COOL = 4;
    // Bit im Betriebsstatus 0x1102 waehrend des Abtauens (beobachtet: 2 -> 18)
    private const STATUS_DEFROST = 16;

    /** Socket nur waehrend eines Buszugriffs */
    private $fp = null;

    // =====================================================================
    // Lebenszyklus
    // =====================================================================

    public function Create()
    {
        parent::Create();

        // Verbindung / Funktionen
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 8899);
        $this->RegisterPropertyInteger('SlaveID', 1);
        $this->RegisterPropertyInteger('Timeout', 3);
        $this->RegisterPropertyBoolean('EnablePolling', true);
        $this->RegisterPropertyInteger('PollInterval', 30);
        $this->RegisterPropertyInteger('ParamInterval', 600);
        $this->RegisterPropertyBoolean('EnableParamWrite', false);
        // Auswahltabelle: welche Variablen angelegt / beschrieben werden
        $this->RegisterPropertyString('Selection', json_encode($this->defaultSelection()));
        $this->RegisterPropertyBoolean('SyncP01', true);
        $this->RegisterPropertyInteger('WriteDelay', 5);
        $this->RegisterPropertyInteger('WriteRetries', 3);
        $this->RegisterPropertyBoolean('EnableControl', false);
        $this->RegisterPropertyBoolean('EnableParamCheck', true);
        $this->RegisterPropertyInteger('NotifyID', 0);

        // Heizregler
        $this->RegisterPropertyInteger('RoomTempVar', 0);
        $this->RegisterPropertyFloat('RoomTarget', 22.0);
        $this->RegisterPropertyFloat('TaCold', -10.0);
        $this->RegisterPropertyFloat('RlCold', 30.0);
        $this->RegisterPropertyFloat('TaWarm', 15.0);
        $this->RegisterPropertyFloat('RlWarm', 23.0);
        $this->RegisterPropertyFloat('Offset', 0.0);
        $this->RegisterPropertyFloat('SpreadFallback', 4.0);
        $this->RegisterPropertyInteger('FlowMin', 24);
        $this->RegisterPropertyInteger('FlowMax', 38);
        $this->RegisterPropertyFloat('HeatLimit', 16.0);
        // Tieflauf-Fuehrung: P02 folgt dem Vorlauf, damit die WP gedrosselt weiterlaeuft
        $this->RegisterPropertyFloat('TrackMaxAbove', 2.0);
        $this->RegisterPropertyFloat('BoostBelow', 3.0);
        $this->RegisterPropertyInteger('BoostAfterMin', 30);
        $this->RegisterPropertyInteger('MinWriteSec', 120);

        // Kuehlen: Taupunktschutz (wirkt auch, wenn die WP-Firmware regelt)
        $this->RegisterPropertyBoolean('EnableDewGuard', false);
        $this->RegisterPropertyString('DewSensors', '[]');
        $this->RegisterPropertyFloat('DewMargin', 2.0);
        $this->RegisterPropertyInteger('CoolTarget', 18);
        $this->RegisterPropertyInteger('DewMaxAgeMin', 60);
        $this->RegisterPropertyFloat('CorrStep', 0.5);
        $this->RegisterPropertyInteger('CorrIntervalMin', 15);
        $this->RegisterPropertyFloat('CorrMax', 3.0);
        $this->RegisterPropertyInteger('CycleStarts', 2);
        $this->RegisterPropertyInteger('CycleWindowMin', 45);
        $this->RegisterPropertyInteger('LockMin', 120);
        $this->RegisterPropertyInteger('BlockSetpoint', 20);

        // Interner Zustand
        $this->RegisterAttributeString('Pending', '{"last":0,"items":{}}');
        $this->RegisterAttributeInteger('LastParamRead', 0);
        $this->RegisterAttributeInteger('LastFreq', 0);
        $this->RegisterAttributeInteger('LastControl', 0);
        $this->RegisterAttributeFloat('TaAvg', -999.0);
        $this->RegisterAttributeFloat('SpreadAvg', -999.0);
        $this->RegisterAttributeFloat('Corr', 0.0);
        $this->RegisterAttributeInteger('LastCorr', 0);
        $this->RegisterAttributeInteger('LastChange', 0);
        $this->RegisterAttributeString('Starts', '[]');
        $this->RegisterAttributeInteger('LockUntil', 0);
        $this->RegisterAttributeBoolean('HeatOff', false);
        $this->RegisterAttributeInteger('FwMode', 0);        // OTC-Modus vor Uebernahme durch das Modul
        $this->RegisterAttributeInteger('BelowSince', 0);
        $this->RegisterAttributeInteger('DefrostUntil', 0);
        $this->RegisterAttributeString('DewNotified', '');
        // Sollstand: Register (dezimal) => Rohwert
        $this->RegisterAttributeString('Reference', '{}');

        $this->RegisterTimer('Poll', 0, 'AVHR_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Flush', 0, 'AVHR_Flush($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->selCache = null;
        if ($this->normalizeSelection()) {
            return;   // ApplyChanges laeuft mit der bereinigten Tabelle erneut
        }

        $this->ensureProfiles();

        // Variablen laut Auswahltabelle anlegen bzw. entfernen
        $write   = $this->ReadPropertyBoolean('EnableParamWrite');
        $active  = 0;
        $removed = [];
        foreach ($this->catalog() as $row) {
            $ident = $row['Ident'];
            $keep  = $this->isActive($ident);
            if (!$keep) {
                $vid = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
                if ($vid !== false) {
                    $this->UnregisterVariable($ident);
                    // Fallback, falls die Variable nicht vom Modul selbst angelegt wurde
                    if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
                        IPS_DeleteVariable($vid);
                    }
                    $removed[] = $ident;
                }
                continue;
            }
            $active++;
            $this->MaintainVariable($ident, $row['VarName'], $row['Type'], $row['Profile'], $row['Pos'], true);
            if ($row['Group'] === 'Parameter' || $row['Group'] === 'Parameter erweitert') {
                if ($write && $row['Writable'] && $this->isWrite($ident)) {
                    $this->EnableAction($ident);
                } else {
                    $this->DisableAction($ident);
                }
            } elseif ($row['Writable']) {
                $this->EnableAction($ident);
            }
        }
        $this->RegisterVariableBoolean('Online', 'Verbindung OK', '', 99);
        $chk = $this->ReadPropertyBoolean('EnableParamCheck');
        $this->MaintainVariable('ParamAlert', 'Parameter weichen vom Sollstand ab', VARIABLETYPE_BOOLEAN, '~Alert', 97, $chk);
        $this->MaintainVariable('ParamDiff', 'Parameter-Abweichungen', VARIABLETYPE_STRING, '', 98, $chk);
        $this->MaintainVariable('RestoreRef', 'Sollstand zurueckschreiben', VARIABLETYPE_BOOLEAN, '~Switch', 96, $chk);
        if ($chk) {
            $this->EnableAction('RestoreRef');
        }
        $this->LogMessage(sprintf('Auswahl: %d Datenpunkte aktiv, %d entfernt%s', $active, count($removed),
            empty($removed) ? '' : ' (' . implode(', ', $removed) . ')'), KL_MESSAGE);

        // Heizregler-Variablen nur bei aktivierter Funktion
        $ctl = $this->ReadPropertyBoolean('EnableControl');
        $this->MaintainVariable('Active', 'Steuerung durch Modul (aus = WP-Firmware)', VARIABLETYPE_BOOLEAN, '~Switch', 900, $ctl);
        if ($ctl) {
            IPS_SetName($this->GetIDForIdent('Active'), 'Steuerung durch Modul (aus = WP-Firmware)');
        }
        $this->MaintainVariable('State', 'Heizregler Status', VARIABLETYPE_STRING, '', 901, $ctl);
        $this->MaintainVariable('AmbientAvg', 'Aussentemperatur (1-h-Mittel)', VARIABLETYPE_FLOAT, '~Temperature', 902, $ctl);
        $this->MaintainVariable('TargetReturn', 'Ziel Ruecklauf', VARIABLETYPE_FLOAT, '~Temperature', 903, $ctl);
        $this->MaintainVariable('TargetFlow', 'Ziel Vorlauf', VARIABLETYPE_FLOAT, '~Temperature', 904, $ctl);
        $this->MaintainVariable('Spread', 'Spreizung Mittel (K)', VARIABLETYPE_FLOAT, '', 905, $ctl);
        $this->MaintainVariable('Correction', 'Raumkorrektur (K)', VARIABLETYPE_FLOAT, '', 906, $ctl);
        $this->MaintainVariable('Starts', 'Starts im Fenster', VARIABLETYPE_INTEGER, '', 907, $ctl);
        $this->MaintainVariable('LockUntil', 'Taktsperre bis', VARIABLETYPE_INTEGER, '~UnixTimestamp', 908, $ctl);
        if ($ctl) {
            $this->EnableAction('Active');
        }

        $dew = $this->ReadPropertyBoolean('EnableDewGuard');
        $this->MaintainVariable('DewPoint', 'Taupunkt (hoechster Raum)', VARIABLETYPE_FLOAT, '~Temperature', 910, $dew);
        $this->MaintainVariable('CoolMin', 'Kuehlen: tiefster erlaubter Sollwert', VARIABLETYPE_FLOAT, '~Temperature', 911, $dew);
        $this->MaintainVariable('DewState', 'Taupunktschutz Status', VARIABLETYPE_STRING, '', 912, $dew);

        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetTimerInterval('Poll', 0);
            $this->SetStatus(201);
            return;
        }
        $this->SetStatus(102);
        $this->SetTimerInterval('Poll', $this->ReadPropertyBoolean('EnablePolling')
            ? max(10, $this->ReadPropertyInteger('PollInterval')) * 1000 : 0);
    }

    // =====================================================================
    // Oeffentliche Funktionen (AVHR_*)
    // =====================================================================

    /** Zyklischer Lauf: ausstehende Befehle schreiben, alles lesen, regeln. */
    public function Update()
    {
        $this->busRun(false);
    }

    /** Schreibverzoegerung abgelaufen. */
    public function Flush()
    {
        $this->SetTimerInterval('Flush', 0);
        $this->busRun(false);
    }

    /** Parameterblock sofort lesen (unabhaengig vom Intervall). */
    public function ReadParameters()
    {
        $this->busRun(true);
    }

    /** Parameter per Skript schreiben, z.B. AVHR_WriteParameter(12345, 45, 52); */
    public function WriteParameter(int $Number, float $Value)
    {
        $def = $this->findParam($Number);
        if ($def === null) {
            throw new Exception("Parameter P$Number unbekannt");
        }
        $this->RequestAction($this->paramIdent($Number), $Value);
    }

    public function ResetLock()
    {
        $this->WriteAttributeInteger('LockUntil', 0);
        $this->WriteAttributeString('Starts', '[]');
        if ($this->ReadPropertyBoolean('EnableControl')) {
            $this->SetValue('LockUntil', 0);
            $this->SetValue('Starts', 0);
        }
        $this->LogMessage('Taktsperre manuell aufgehoben', KL_MESSAGE);
    }

    /**
     * Aktuellen Stand der WP (0x1000-0x1005, P01-P115) als Sollstand merken.
     * Weicht die WP vom bisherigen Sollstand ab, wird nicht gespeichert: sonst
     * gingen geaenderte, noch nicht zurueckgeschriebene Sollwerte verloren.
     */
    public function SaveReference()
    {
        $this->saveReferenceRun(false);
    }

    /** Wie SaveReference, uebernimmt Abweichungen aber ohne Rueckfrage (z.B. nach Aenderung am Bedienteil). */
    public function SaveReferenceForce()
    {
        $this->saveReferenceRun(true);
    }

    private function saveReferenceRun(bool $force): void
    {
        $is = $this->withBus(function () {
            return $this->readSettings();
        });
        echo $is === null ? 'WP nicht erreichbar - Sollstand nicht gespeichert' : $this->saveReferenceFrom($is, $force);
    }

    private function saveReferenceFrom(array $is, bool $force): string
    {
        $old  = $this->reference();
        $diff = $this->diffRegs($old, $is);
        if (!$force && !empty($diff)) {
            $lines = [];
            foreach ($diff as $reg => $raw) {
                $lines[] = sprintf('%s: Sollstand %s, WP %s', $this->regLabel($reg),
                    $this->regValue($reg, $old[$reg]), $this->regValue($reg, $raw));
            }
            return "Nicht gespeichert - die WP weicht vom Sollstand ab:\n" . implode("\n", $lines)
                . "\n\nSollstand an die WP: \"Sollstand zurückschreiben\".\n"
                . 'Stand der WP übernehmen: "Abweichungen als Sollstand übernehmen".';
        }
        $this->WriteAttributeString('Reference', json_encode($is));
        $this->LogMessage(sprintf('Sollstand gespeichert (%d Register)', count($is)), KL_MESSAGE);
        $this->checkReference($is);
        return sprintf('Sollstand gespeichert (%d Register)', count($is));
    }

    /** Einen Sollwert im gespeicherten Sollstand aendern (Anzeigeeinheit, z.B. "8.0"); schreibt nichts an die WP. */
    public function SetReferenceValue(int $Register, string $Value)
    {
        $ref = $this->reference();
        if (!isset($ref[$Register])) {
            echo sprintf('0x%04X ist nicht im Sollstand', $Register);
            return;
        }
        $v = str_replace(',', '.', trim($Value));
        if (!is_numeric($v)) {
            echo "Ungueltiger Wert: $Value";
            return;
        }
        $label = $this->regLabel($Register);
        [$min, $max] = $this->regRange($Register);
        if ($min !== null && ((float) $v < $min || (float) $v > $max)) {
            echo sprintf('%s: %s ausserhalb %s-%s', $label, $v, $min, $max);
            return;
        }
        $ref[$Register] = ((int) round((float) $v * $this->regDiv($Register))) & 0xFFFF;
        $this->WriteAttributeString('Reference', json_encode($ref));
        $this->LogMessage(sprintf('Sollstand geaendert: %s = %s', $label, $this->regValue($Register, $ref[$Register])), KL_MESSAGE);
        $last = $this->lastSettings();
        if (!empty($last)) {
            $this->checkReference($last);
        }
        echo sprintf('Sollstand %s = %s gespeichert', $label, $this->regValue($Register, $ref[$Register]));
    }

    /** Alle Abweichungen vom Sollstand zurueckschreiben, Ein/Aus zuletzt. */
    public function RestoreReference()
    {
        $ref = $this->reference();
        if (empty($ref)) {
            echo 'Kein Sollstand gespeichert';
            return;
        }
        $msg = $this->withBus(function () use ($ref) {
            $is = $this->readSettings();
            if ($is === null) {
                return 'WP nicht erreichbar';
            }
            $todo = $this->diffRegs($ref, $is);
            if (empty($todo)) {
                return 'Alle Werte entsprechen bereits dem Sollstand';
            }
            // Parameter, dann Modus, dann Sollwerte, Ein/Aus zuletzt
            uksort($todo, function ($a, $b) {
                $rank = function ($r) {
                    return $r === self::REG_ONOFF ? 3 : ($r === self::REG_MODE ? 1 : ($r >= 0x2000 ? 0 : 2));
                };
                return [$rank($a), $a] <=> [$rank($b), $b];
            });
            $lines = [];
            foreach (array_keys($todo) as $reg) {
                $ok      = $this->writeReg($reg, $ref[$reg]);
                $lines[] = sprintf('%s: %s', $this->regLabel($reg), $ok ? 'geschrieben' : 'FEHLER');
                usleep(120000);
            }
            usleep(250000);
            $after = $this->readSettings();
            $left  = $after === null ? $todo : $this->diffRegs($ref, $after);
            $this->checkReference($after ?? $is);
            $this->LogMessage('Sollstand zurueckgeschrieben: ' . implode('; ', $lines), empty($left) ? KL_MESSAGE : KL_ERROR);
            return implode("\n", $lines) . "\n\n" . (empty($left) ? 'Rueckgelesen: alles OK'
                : 'Weicht nach dem Schreiben noch ab: ' . implode(', ', array_map(function ($r) {
                    return $this->regLabel($r);
                }, array_keys($left))));
        });
        echo $msg ?? 'Bus belegt oder WP nicht erreichbar';
        $this->ReadParameters();   // Variablen auffrischen
    }

    public function RequestAction($Ident, $Value)
    {
        // Schalter in der Visu: Sollstand zurueckschreiben, danach wieder aus
        if ($Ident === 'RestoreRef') {
            if (!$Value) {
                return;
            }
            $this->SetValue('RestoreRef', true);
            ob_start();   // Ergebnis steht im Log, kein Popup in der Visu
            try {
                $this->RestoreReference();
            } finally {
                ob_end_clean();
                $this->SetValue('RestoreRef', false);
            }
            return;
        }

        // Umschalten Modul <-> WP-Firmware. Das Modul braucht "Heizen" statt OTC;
        // der OTC-Modus wird gemerkt und beim Zurueckschalten wiederhergestellt.
        if ($Ident === 'Active') {
            $on = (bool) $Value;
            if ($on === (bool) $this->GetValue('Active')) {
                return;
            }
            $this->SetValue('Active', $on);
            $mode = (int) $this->GetValue('Mode');
            if ($on && isset(self::OTC_TO_HEAT[$mode])) {
                $this->WriteAttributeInteger('FwMode', $mode);
                $this->SetValue('Mode', self::OTC_TO_HEAT[$mode]);
                $this->queue('Mode', ['mode' => self::OTC_TO_HEAT[$mode]]);
            } elseif (!$on && $this->ReadAttributeInteger('FwMode') > 0) {
                $fw = $this->ReadAttributeInteger('FwMode');
                $this->WriteAttributeInteger('FwMode', 0);
                if (isset(self::OTC_TO_HEAT[$fw]) && $mode === self::OTC_TO_HEAT[$fw]) {
                    $this->SetValue('Mode', $fw);
                    $this->queue('Mode', ['mode' => $fw]);
                }
            }
            $this->SetValue('State', $on ? 'Modul uebernimmt beim naechsten Lauf' : 'aus - WP-Firmware regelt');
            $this->LogMessage($on ? 'Steuerung durch Modul eingeschaltet' : 'Steuerung an WP-Firmware zurueckgegeben', KL_MESSAGE);
            return;
        }

        // Betriebsmodus
        if ($Ident === 'Mode') {
            $v = (int) $Value;
            if (!isset(self::MODES[$v])) {
                echo "Unbekannter Modus $v";
                return;
            }
            $this->SetValue('Mode', $v);
            $this->queue('Mode', ['mode' => $v]);
            return;
        }

        // Sollwerte / Ein-Aus
        foreach (self::SETPOINTS as [$ident, $name, $reg, $profile, $min, $max]) {
            if ($Ident !== $ident) {
                continue;
            }
            $v = (int) round((float) $Value);
            if ($min === null || $v < $min || $v > $max) {
                echo "$name: $v ausserhalb $min-$max";
                return;
            }
            if ($ident === 'P02_HeatSet' && $this->controlActive()) {
                echo 'Hinweis: Heizregler ist aktiv und ueberschreibt den Sollwert beim naechsten Lauf.';
            }
            $this->SetValue($ident, $v);
            $this->queue($ident, ['reg' => $reg, 'raw' => $v & 0xFFFF]);
            return;
        }

        // Systemparameter
        if (preg_match('/^P(\d{3})$/', (string) $Ident, $m)) {
            $nr  = (int) $m[1];
            $def = $this->findParam($nr);
            if ($def === null) {
                echo "P$nr unbekannt";
                return;
            }
            [$n, $off, $div, $label, $min, $max] = $def;
            if (!$this->ReadPropertyBoolean('EnableParamWrite')) {
                echo 'Parameter schreiben ist in der Instanz deaktiviert';
                return;
            }
            if ($min === null) {
                echo sprintf('P%02d %s ist schreibgeschuetzt', $n, $label);
                return;
            }
            if (!$this->isWrite($Ident)) {
                echo sprintf('P%02d %s: in der Auswahltabelle ist "Schreiben" nicht angehakt', $n, $label);
                return;
            }
            $val = (float) $Value;
            if ($val < $min || $val > $max) {
                echo sprintf('P%02d %s: %s ausserhalb %s-%s', $n, $label, $val, $min, $max);
                return;
            }
            $raw = (int) round($val * $div);
            $this->SetValue($Ident, $div == 1 ? (int) $raw : $raw / $div);
            $this->queue($Ident, ['reg' => 0x2000 + $off, 'raw' => $raw & 0xFFFF, 'param' => true]);
            $this->LogMessage(sprintf('P%02d %s -> %s (roh %d) vorgemerkt', $n, $label, $val, $raw), KL_MESSAGE);
            return;
        }

        throw new Exception('Ungueltiger Ident ' . $Ident);
    }

    // =====================================================================
    // Buszugriff
    // =====================================================================

    private function busRun(bool $forceParams): void
    {
        if ($this->GetStatus() !== 102) {
            return;
        }
        $sem = 'AVHR_Bus_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 15000)) {
            $this->SendDebug('Bus', 'belegt - Lauf uebersprungen', 0);
            return;
        }
        try {
            if (!$this->connect()) {
                $this->SetValue('Online', false);
                return;
            }

            // 1. Ausstehende Schreibbefehle
            $res = $this->flushPending();
            if ($res['count'] > 0) {
                usleep(250000);
            }
            $skip = array_keys($this->pendingLoad()['items']);

            // 2. Steuerblock 0x1000-0x1005
            $ctrl = $this->readBlock(0x1000, 6);
            if ($ctrl !== null) {
                foreach (self::SETPOINTS as [$ident, $name, $reg, $profile, $min, $max]) {
                    if (isset($ctrl[$reg]) && !in_array($ident, $skip, true) && $this->isActive($ident)) {
                        $this->SetValue($ident, $this->signed($ctrl[$reg]));
                    }
                }
            }

            // 3. Betriebswerte, Statistik
            usleep(100000);
            $raw = $this->readBlock(0x1102, 0x24);
            if ($raw !== null) {
                $this->applyDefs(self::SENSORS, $raw);
            }
            usleep(80000);
            $stat = $this->readBlock(0x1203, 2);
            if ($stat !== null) {
                $this->applyDefs(self::STATS, $stat);
            }
            $this->SetValue('Online', $ctrl !== null && $raw !== null);

            // 4. Parameter
            $params = null;
            $anyStd = $this->anyActive(self::PARAMS);
            $anyExt = $this->anyActive(self::PARAMS_EXT);
            $due    = time() - $this->ReadAttributeInteger('LastParamRead') >= $this->ReadPropertyInteger('ParamInterval');
            if (($anyStd || $anyExt) && ($forceParams || $due || $res['params'])) {
                if ($anyStd || $res['params']) {
                    usleep(100000);
                    $params = $this->readBlock(0x2001, 0x6F);
                    if ($params !== null) {
                        $this->applyParams(self::PARAMS, $params, $skip);
                    }
                }
                $this->WriteAttributeInteger('LastParamRead', time());
                if ($anyExt) {
                    usleep(100000);
                    $ext = $this->readBlock(0x2070, 0x17);
                    if ($ext !== null) {
                        $this->applyParams(self::PARAMS_EXT, $ext, $skip);
                    }
                }
            }

            // 5. Rueckkontrolle der geschriebenen Werte
            foreach ($res['expect'] as $reg => $val) {
                $is = $ctrl[$reg] ?? $params[$reg] ?? null;
                if ($is !== null && $is !== $val) {
                    $this->LogMessage(sprintf('0x%04X: geschrieben %d, WP meldet %d', $reg, $val, $is), KL_WARNING);
                }
            }

            // 5b. Vergleich mit dem Sollstand (nur wenn der Parameterblock frisch ist)
            if ($ctrl !== null && $params !== null && empty($skip)) {
                $this->checkReference($ctrl + $params);
            }

            // 6. Betriebsmodus zurueckrechnen
            if ($ctrl !== null && !in_array('Mode', $skip, true) && $this->isActive('Mode')) {
                usleep(80000);
                $otc = $params[self::REG_P19] ?? $this->readOne(self::REG_P19);
                $m   = $this->matchMode($ctrl[self::REG_MODE], $otc);
                if ($m !== null) {
                    $this->SetValue('Mode', $m);
                }
            }

            // 7. Heizregler
            if ($raw !== null && $stat !== null && $this->controlActive()) {
                $this->control();
            } elseif ($raw !== null) {
                $this->WriteAttributeInteger('LastFreq', (int) $raw[0x1115]);
            }

            // 8. Taupunktschutz im Kuehlbetrieb (unabhaengig davon, wer regelt)
            if ($raw !== null && $stat !== null && $ctrl !== null && $this->ReadPropertyBoolean('EnableDewGuard')) {
                $this->dewGuard();
            }
        } finally {
            if (is_resource($this->fp)) {
                @fclose($this->fp);
            }
            $this->fp = null;
            IPS_SemaphoreLeave($sem);
        }
    }

    /**
     * Schreibt alle reifen Befehle. Reihenfolge: Modus, Sollwerte, Parameter,
     * Ein/Aus zuletzt.
     */
    private function flushPending(): array
    {
        $out   = ['count' => 0, 'expect' => [], 'params' => false];
        $items = $this->pendingTakeRipe();
        if (empty($items)) {
            return $out;
        }

        $order = array_keys($items);
        usort($order, function ($a, $b) {
            $rank = function ($k) {
                return $k === 'Mode' ? 0 : ($k === 'P00_OnOff' ? 3 : (strpos($k, 'P0') === 0 && strpos($k, '_') ? 1 : 2));
            };
            return $rank($a) <=> $rank($b);
        });

        $failed = [];
        foreach ($order as $key) {
            $item = $items[$key];
            $ok   = true;

            if ($key === 'Mode') {
                [$label, $bits, $otc] = self::MODES[$item['mode']];
                $ok = $this->writeReg(self::REG_MODE, $bits);
                usleep(120000);
                $ok = $this->writeReg(self::REG_P19, $otc) && $ok;
                $ref = [self::REG_MODE => $bits, self::REG_P19 => $otc];
                if ($this->ReadPropertyBoolean('SyncP01')) {
                    usleep(120000);
                    $ok = $this->writeReg(self::REG_P01, $bits) && $ok;
                    $ref[self::REG_P01] = $bits;
                }
                if ($ok) {
                    $this->referenceUpdate($ref);
                }
                $out['expect'][self::REG_MODE] = $bits;
                $out['params']                 = true;
                $this->LogMessage("Modus $label -> Bits $bits, OTC $otc, ok=" . var_export($ok, true), KL_MESSAGE);
            } else {
                $ok = $this->writeReg($item['reg'], $item['raw']);
                $out['expect'][$item['reg']] = $item['raw'];
                if ($ok) {
                    $this->referenceUpdate([$item['reg'] => $item['raw']]);
                }
                if (!empty($item['param'])) {
                    $out['params'] = true;
                }
                $this->LogMessage(sprintf('%s -> 0x%04X = %d, ok=%s', $key, $item['reg'], $item['raw'],
                    var_export($ok, true)), KL_MESSAGE);
            }
            if (!$ok) {
                $failed[$key] = $item;
            }
            $out['count']++;
            usleep(120000);
        }

        if (!empty($failed)) {
            $this->pendingRequeue($failed);
        }
        return $out;
    }

    // =====================================================================
    // Sollstand (Erkennung von zurueckgesetzten Parametern)
    // =====================================================================

    /** P87 loest selbst einen Werksreset aus - nie vergleichen/schreiben */
    private const REF_EXCLUDE = [0x2055];

    /** Eigener Buszugriff fuer Formular-Buttons; null = Bus belegt/offline */
    private function withBus(callable $fn)
    {
        if (trim($this->ReadPropertyString('Host')) === '') {
            return null;
        }
        $sem = 'AVHR_Bus_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 15000)) {
            return null;
        }
        try {
            return $this->connect() ? $fn() : null;
        } finally {
            if (is_resource($this->fp)) {
                @fclose($this->fp);
            }
            $this->fp = null;
            IPS_SemaphoreLeave($sem);
        }
    }

    /** Steuerblock + Parameterblock roh, Register => Wert; null bei Lesefehler */
    private function readSettings(): ?array
    {
        $ctrl = $this->readBlock(0x1000, 6);
        usleep(100000);
        $params = $this->readBlock(0x2001, 0x6F);
        if ($ctrl === null || $params === null) {
            return null;
        }
        $all = $ctrl + $params;
        foreach (self::REF_EXCLUDE as $r) {
            unset($all[$r]);
        }
        return $all;
    }

    private function reference(): array
    {
        $ref = [];
        foreach (json_decode($this->ReadAttributeString('Reference'), true) ?: [] as $reg => $v) {
            $ref[(int) $reg] = (int) $v;
        }
        return $ref;
    }

    /** Eigene, erfolgreiche Schreibzugriffe in den Sollstand uebernehmen */
    private function referenceUpdate(array $regs): void
    {
        $ref = $this->reference();
        if (empty($ref)) {
            return;
        }
        foreach ($regs as $reg => $raw) {
            if (isset($ref[$reg])) {
                $ref[$reg] = $raw & 0xFFFF;
            }
        }
        $this->WriteAttributeString('Reference', json_encode($ref));
    }

    /** Register, deren Ist-Wert vom Sollstand abweicht: Register => Istwert */
    private function diffRegs(array $ref, array $is): array
    {
        $out = [];
        foreach ($ref as $reg => $want) {
            if (isset($is[$reg]) && $is[$reg] !== $want && !in_array($reg, self::REF_EXCLUDE, true)) {
                $out[$reg] = $is[$reg];
            }
        }
        return $out;
    }

    private function regLabel(int $reg): string
    {
        if ($reg === self::REG_MODE) {
            return 'Modus-Register';
        }
        foreach (self::SETPOINTS as [$ident, $name, $r]) {
            if ($r === $reg) {
                return $name;
            }
        }
        $def = $this->paramByReg($reg);
        return $def === null ? sprintf('0x%04X', $reg) : sprintf('P%02d %s', $def[0], $def[3]);
    }

    private function paramByReg(int $reg): ?array
    {
        foreach (array_merge(self::PARAMS, self::PARAMS_EXT) as $def) {
            if (0x2000 + $def[1] === $reg) {
                return $def;
            }
        }
        return null;
    }

    /** Teiler Rohwert -> Anzeige (auch < 1, z.B. P60 mit 0.1) */
    private function regDiv(int $reg): float
    {
        return (float) ($this->paramByReg($reg)[2] ?? 1);
    }

    /** [min, max] in Anzeigeeinheit; [null, null] = nur lesen bzw. unbekannt */
    private function regRange(int $reg): array
    {
        foreach (self::SETPOINTS as [$ident, $name, $r, $profile, $min, $max]) {
            if ($r === $reg) {
                return [$min, $max];
            }
        }
        $def = $this->paramByReg($reg);
        return $def === null ? [null, null] : [$def[4], $def[5]];
    }

    /** Anzeigewert eines Rohwerts (Teiler der Parameter, Vorzeichen) */
    private function regValue(int $reg, int $raw): string
    {
        $v   = $this->signed($raw);
        $div = $this->regDiv($reg);
        return $div == 1 ? (string) $v : (string) round($v / $div, 2);
    }

    /** Zuletzt gelesener Stand (fuer Tabelle und Vergleich nach Aenderung) */
    private function lastSettings(): array
    {
        $out = [];
        foreach (json_decode($this->GetBuffer('LastSettings'), true) ?: [] as $reg => $v) {
            $out[(int) $reg] = (int) $v;
        }
        return $out;
    }

    /** Vergleicht, setzt Variablen, meldet nur beim Wechsel der Abweichungen. */
    private function checkReference(array $is): void
    {
        $this->SetBuffer('LastSettings', json_encode($is));
        if (!$this->ReadPropertyBoolean('EnableParamCheck')) {
            return;
        }
        $ref = $this->reference();
        if (empty($ref)) {
            $this->SetValue('ParamDiff', 'Kein Sollstand gespeichert');
            return;
        }
        $diff  = $this->diffRegs($ref, $is);
        $lines = [];
        foreach ($diff as $reg => $raw) {
            $lines[] = sprintf('%s: soll %s, ist %s', $this->regLabel($reg),
                $this->regValue($reg, $ref[$reg]), $this->regValue($reg, $raw));
        }
        $text = empty($lines) ? 'keine' : implode("\n", $lines);
        if ($text === $this->GetValue('ParamDiff')) {
            return;
        }
        $this->SetValue('ParamDiff', $text);
        $this->SetValue('ParamAlert', !empty($lines));
        if (empty($lines)) {
            $this->LogMessage('Parameter entsprechen wieder dem Sollstand', KL_MESSAGE);
            return;
        }
        $this->LogMessage(sprintf('%d Parameter weichen vom Sollstand ab (Reset nach Stromausfall?): %s',
            count($lines), implode('; ', $lines)), KL_ERROR);
        $this->notify('Avarma: Parameter abweichend',
            sprintf('%d Werte weichen vom Sollstand ab, z.B. %s. In der Instanz "Sollstand zurueckschreiben".',
                count($lines), $lines[0]));
    }

    /** Push ueber Kachel-Visualisierung oder WebFront, je nach gewaehlter Instanz */
    private function notify(string $title, string $text): void
    {
        $id = $this->ReadPropertyInteger('NotifyID');
        if ($id <= 0 || !IPS_InstanceExists($id)) {
            return;
        }
        try {
            // TargetID 0: die Instanz liegt meist nicht im Bereich der Visu, das lehnt Symcon ab
            // Kachel-Visualisierung; alles andere wird als WebFront-Konfigurator behandelt
            if (IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}') {
                VISU_PostNotification($id, $title, $text, 'Warning', 0);
            } else {
                WFC_PushNotification($id, substr($title, 0, 32), substr($text, 0, 256), 'alarm', 0);
            }
        } catch (Throwable $e) {
            $this->LogMessage('Push fehlgeschlagen: ' . $e->getMessage(), KL_WARNING);
        }
    }

    // =====================================================================
    // Heizregler
    // =====================================================================

    private function controlActive(): bool
    {
        return $this->ReadPropertyBoolean('EnableControl')
            && @$this->GetIDForIdent('Active') > 0
            && $this->GetValue('Active');
    }

    private function control(): void
    {
        $now   = time();
        $rm    = (int) $this->GetValue('S4612_RunningMode');
        $freq  = (int) $this->GetValue('C15_CompFreq');
        $vl    = (float) $this->GetValue('C08_WaterOut');
        $dt    = (float) $this->GetValue('C11_DeltaT');
        $ta    = (float) $this->GetValue('C02_Ambient');
        $cur   = (int) $this->GetValue('P02_HeatSet');

        // ---- Starts zaehlen (WW-Starts nicht) ----
        $starts    = json_decode($this->ReadAttributeString('Starts'), true) ?: [];
        $lockUntil = $this->ReadAttributeInteger('LockUntil');
        $blocked   = $lockUntil > $now || $this->ReadAttributeBoolean('HeatOff');
        if ($this->ReadAttributeInteger('LastFreq') === 0 && $freq > 0 && $rm !== self::RM_DHW && !$blocked) {
            $starts[] = $now;
            $this->SendDebug('Start', "Verdichterstart mit $freq Hz", 0);
        }
        $this->WriteAttributeInteger('LastFreq', $freq);
        $window = $this->ReadPropertyInteger('CycleWindowMin') * 60;
        $starts = array_values(array_filter($starts, function ($t) use ($now, $window) {
            return $now - $t <= $window;
        }));
        if ($lockUntil <= $now && count($starts) >= $this->ReadPropertyInteger('CycleStarts')) {
            $lockUntil = $now + $this->ReadPropertyInteger('LockMin') * 60;
            $this->WriteAttributeInteger('LockUntil', $lockUntil);
            $this->LogMessage(sprintf('Taktsperre: %d Starts in %d min -> Pause bis %s',
                count($starts), $window / 60, date('H:i', $lockUntil)), KL_WARNING);
            $starts = [];
        }
        $this->WriteAttributeString('Starts', json_encode($starts));
        $this->SetValue('Starts', count($starts));
        $this->SetValue('LockUntil', $lockUntil > $now ? $lockUntil : 0);

        // ---- Aussentemperatur mitteln (Zeitkonstante 1 h) ----
        $last  = $this->ReadAttributeInteger('LastControl');
        $step  = $last > 0 ? max(1, min(3600, $now - $last)) : 0;
        $this->WriteAttributeInteger('LastControl', $now);
        $taAvg = $this->ReadAttributeFloat('TaAvg');
        $taAvg = ($taAvg < -100 || $step === 0) ? ($taAvg < -100 ? $ta : $taAvg)
            : $taAvg + ($step / ($step + 3600)) * ($ta - $taAvg);
        $this->WriteAttributeFloat('TaAvg', $taAvg);
        $this->SetValue('AmbientAvg', round($taAvg, 1));

        // ---- Plausibilitaet ----
        $mode = (int) $this->GetValue('Mode');
        if (!in_array($mode, [2, 3], true)) {
            $this->SetValue('State', isset(self::OTC_TO_HEAT[$mode])
                ? 'pausiert: OTC aktiv - Steuerung aus- und wieder einschalten, dann stellt das Modul auf "Heizen" um'
                : 'pausiert: Betriebsmodus ist nicht "Heizen" bzw. "Trinkwasser + Heizen"');
            return;
        }
        $p67 = $this->readOne(self::REG_P67);
        if ($p67 !== null && $p67 !== 0) {
            $this->SetValue('State', 'pausiert: Raumthermostat aktiv (P67 = 1)');
            return;
        }
        if ($rm === self::RM_DHW) {
            $this->SetValue('State', 'Trinkwasser laeuft - Heizregler wartet');
            return;
        }
        $running = $freq > 0 && $rm === self::RM_HEAT;

        // ---- Spreizung lernen ----
        $spread = $this->ReadAttributeFloat('SpreadAvg');
        if ($spread < -100) {
            $spread = $this->ReadPropertyFloat('SpreadFallback');
        }
        if ($running && $dt >= 0.5 && $dt <= 12.0) {
            $spread += 0.1 * ($dt - $spread);
        }
        $this->WriteAttributeFloat('SpreadAvg', $spread);
        $this->SetValue('Spread', round($spread, 1));

        // ---- Raumkorrektur ----
        $corr    = $this->ReadAttributeFloat('Corr');
        $roomVid = $this->ReadPropertyInteger('RoomTempVar');
        if ($roomVid > 0 && IPS_VariableExists($roomVid)) {
            if ($now - $this->ReadAttributeInteger('LastCorr') >= $this->ReadPropertyInteger('CorrIntervalMin') * 60) {
                $diff = $this->ReadPropertyFloat('RoomTarget') - (float) GetValue($roomVid);
                $s    = $this->ReadPropertyFloat('CorrStep');
                $mx   = $this->ReadPropertyFloat('CorrMax');
                if ($diff > 0.2) {
                    $corr = min($mx, $corr + $s);
                } elseif ($diff < -0.2) {
                    $corr = max(-$mx, $corr - $s);
                }
                $this->WriteAttributeFloat('Corr', $corr);
                $this->WriteAttributeInteger('LastCorr', $now);
            }
        } else {
            $corr = 0.0;
            $this->WriteAttributeFloat('Corr', 0.0);
        }
        $this->SetValue('Correction', $corr);

        // ---- Ziele ----
        $rlTarget   = $this->curve($taAvg) + $this->ReadPropertyFloat('Offset');
        $flowTarget = max($this->ReadPropertyInteger('FlowMin'),
            min($this->ReadPropertyInteger('FlowMax'), $rlTarget + $spread + $corr));
        $this->SetValue('TargetReturn', round($rlTarget, 1));
        $this->SetValue('TargetFlow', round($flowTarget, 1));
        $want = (int) round($flowTarget);

        // ---- Heizgrenze (1 K Hysterese) ----
        $limit   = $this->ReadPropertyFloat('HeatLimit');
        $heatOff = $this->ReadAttributeBoolean('HeatOff');
        if (!$heatOff && $taAvg >= $limit) {
            $heatOff = true;
        } elseif ($heatOff && $taAvg <= $limit - 1.0) {
            $heatOff = false;
        }
        $this->WriteAttributeBoolean('HeatOff', $heatOff);

        // ---- Sperren: laufenden Zyklus nicht abwuergen ----
        $block = $this->ReadPropertyInteger('BlockSetpoint');
        $lock  = $lockUntil > $now;
        if ($heatOff || $lock) {
            $what = $heatOff ? sprintf('Heizgrenze (Mittel %.1f >= %.1f)', $taAvg, $limit)
                : 'Taktsperre bis ' . date('H:i', $lockUntil);
            if ($running) {
                $this->SetValue('State', "$what - laufender Zyklus darf zu Ende laufen");
                return;
            }
            $this->setpoint($block, $what);
            $this->SetValue('State', "$what - Sollwert $block °C");
            return;
        }

        // ---- Abtauen: nicht nachregeln, danach 5 min warten, bis der Vorlauf wieder steht ----
        if (((int) $this->GetValue('C31_BetriebsStatus') & self::STATUS_DEFROST) !== 0) {
            $this->WriteAttributeInteger('DefrostUntil', $now + 300);
        }
        if ($now < $this->ReadAttributeInteger('DefrostUntil')) {
            $this->SetValue('State', sprintf('Abtauen - Sollwert bleibt %d °C', $cur));
            return;
        }

        // ---- Tieflauf-Fuehrung ----
        $rl     = (float) $this->GetValue('C07_WaterIn');
        $below  = $running && $rl < $rlTarget - $this->ReadPropertyFloat('BoostBelow');
        $bSince = $below ? ($this->ReadAttributeInteger('BelowSince') ?: $now) : 0;
        $this->WriteAttributeInteger('BelowSince', $bSince);
        [$next, $why] = $this->trackStep($running, $vl, $cur, $flowTarget,
            $bSince > 0 && $now - $bSince >= $this->ReadPropertyInteger('BoostAfterMin') * 60);

        // Schreibbremse: Anheben gegen drohendes Abschalten sofort, sonst hoechstens alle MinWriteSec
        $urgent = $next > $cur && $vl >= $cur + 0.8;
        if ($next !== $cur && !$urgent && $now - $this->ReadAttributeInteger('LastChange') < $this->ReadPropertyInteger('MinWriteSec')) {
            $why .= ' (wartet, Schreibbremse)';
            $next = $cur;
        }

        $this->setpoint($next, $why);
        $this->SetValue('State', sprintf('%s | Soll %d °C (Ziel %.1f), Vorlauf %.1f, %d Hz',
            $why, $next, $flowTarget, $vl, $freq));
    }

    /**
     * Naechster Sollwert Heizen. Die Firmware drosselt erst, wenn der Vorlauf
     * den Sollwert erreicht, und schaltet ca. 1 K darueber ab. Laeuft der
     * Verdichter, steht P02 deshalb knapp unter dem Vorlauf: die WP bleibt
     * gedrosselt (bis P46) und erreicht die Abschaltschwelle nicht. Obergrenze
     * Ziel + TrackMaxAbove, darueber darf sie abschalten. Reicht die
     * Tieflauf-Leistung nicht (Ruecklauf lange unter Ziel), gibt $boost frei.
     * ponytail: Verhalten der Firmware aus Messdaten abgeleitet, nicht vom Hersteller bestaetigt.
     */
    private function trackStep(bool $running, float $vl, int $cur, float $flowTarget, bool $boost): array
    {
        $want = (int) round($flowTarget);
        if (!$running) {
            return [$want, 'Verdichter aus - Sollwert auf Ziel'];
        }
        if ($boost) {
            return [max($cur, $want), 'Leistung frei: Ruecklauf zu lange unter Ziel'];
        }
        $hold = (int) floor($vl + 0.1);
        $cap  = (int) floor($flowTarget + $this->ReadPropertyFloat('TrackMaxAbove'));
        if ($hold > $cap) {
            return [$cur, sprintf('Obergrenze %d °C erreicht - WP darf abschalten', $cap)];
        }
        return [$hold, 'Tieflauf: Sollwert folgt Vorlauf'];
    }

    // =====================================================================
    // Taupunktschutz (Kuehlen)
    // =====================================================================

    /** Taupunkt nach Magnus (gueltig ca. -45..60 °C) */
    private function dewPoint(float $t, float $rh): float
    {
        $g = log(max(1.0, min(100.0, $rh)) / 100.0) + 17.62 * $t / (243.12 + $t);
        return 243.12 * $g / (17.62 - $g);
    }

    /**
     * Hoechster Taupunkt aus den Raumfuehlern, null wenn kein Fuehlerpaar
     * gueltig ist (fehlt, veraltet oder unplausibel).
     */
    private function maxDewPoint(): ?float
    {
        $maxAge = $this->ReadPropertyInteger('DewMaxAgeMin') * 60;
        $best   = null;
        foreach (json_decode($this->ReadPropertyString('DewSensors'), true) ?: [] as $row) {
            $t = (int) ($row['Temp'] ?? 0);
            $h = (int) ($row['Hum'] ?? 0);
            if (!IPS_VariableExists($t) || !IPS_VariableExists($h)) {
                continue;
            }
            if (time() - max(IPS_GetVariable($t)['VariableUpdated'], 0) > $maxAge
                || time() - max(IPS_GetVariable($h)['VariableUpdated'], 0) > $maxAge) {
                continue;
            }
            $tv = (float) GetValue($t);
            $hv = (float) GetValue($h);
            if ($hv < 5 || $hv > 100 || $tv < 5 || $tv > 40) {
                continue;
            }
            $dp   = $this->dewPoint($tv, $hv);
            $best = $best === null ? $dp : max($best, $dp);
        }
        return $best;
    }

    /** Sollwert Kuehlen und Begruendung; 25 °C (Maximum) sperrt das Kuehlen praktisch. */
    private function coolSetpoint(?float $dew, float $vl, float $rl, bool $cooling): array
    {
        if ($dew === null) {
            return [25, 'kein gueltiger Feuchtefuehler - Kuehlen gesperrt (Sollwert 25 °C)'];
        }
        if ($cooling && min($vl, $rl) < $dew + 1.0) {
            return [25, sprintf('Wasser %.1f °C nahe Taupunkt %.1f °C - Kuehlen gesperrt', min($vl, $rl), $dew)];
        }
        $min = (int) ceil($dew + $this->ReadPropertyFloat('DewMargin'));
        $set = max($this->ReadPropertyInteger('CoolTarget'), $min);
        return [min(25, max(7, $set)), sprintf('Taupunkt %.1f °C, Sollwert Kuehlen %d °C', $dew, min(25, $set))];
    }

    private function dewGuard(): void
    {
        $dew = $this->maxDewPoint();
        $this->SetValue('DewPoint', $dew === null ? 0.0 : round($dew, 1));
        $this->SetValue('CoolMin', $dew === null ? 25.0 : (float) ceil($dew + $this->ReadPropertyFloat('DewMargin')));
        if (!in_array((int) $this->GetValue('Mode'), [4, 5], true)) {
            $this->SetValue('DewState', 'kein Kuehlbetrieb');
            $this->WriteAttributeString('DewNotified', '');
            return;
        }
        $cooling = (int) $this->GetValue('S4612_RunningMode') === self::RM_COOL && (int) $this->GetValue('C15_CompFreq') > 0;
        [$set, $why] = $this->coolSetpoint($dew, (float) $this->GetValue('C08_WaterOut'),
            (float) $this->GetValue('C07_WaterIn'), $cooling);
        $this->SetValue('DewState', $why);
        if ($set === 25 && $this->ReadAttributeString('DewNotified') !== $why) {
            $this->LogMessage('Taupunktschutz: ' . $why, KL_WARNING);
            $this->notify('Avarma: Kuehlen gesperrt', $why);
        }
        $this->WriteAttributeString('DewNotified', $set === 25 ? $why : '');
        $cur = (int) $this->GetValue('P03_CoolSet');
        if ($cur === $set) {
            return;
        }
        usleep(100000);
        if ($this->writeReg(0x1003, $set)) {
            $this->referenceUpdate([0x1003 => $set]);
            $this->SetValue('P03_CoolSet', $set);
            $this->LogMessage(sprintf('Sollwert Kuehlen %d -> %d (%s)', $cur, $set, $why), KL_MESSAGE);
        } else {
            $this->LogMessage("Sollwert Kuehlen $set konnte nicht geschrieben werden", KL_ERROR);
        }
    }

    /** Schreibt P02 direkt (wir sind bereits im Buszugriff). */
    private function setpoint(int $value, string $why): void
    {
        $value = max(10, min(75, $value));
        $cur   = (int) $this->GetValue('P02_HeatSet');
        if ($cur === $value) {
            return;
        }
        usleep(100000);
        if ($this->writeReg(0x1002, $value)) {
            $this->referenceUpdate([0x1002 => $value]);
            $this->SetValue('P02_HeatSet', $value);
            $this->WriteAttributeInteger('LastChange', time());
            $this->LogMessage(sprintf('Sollwert Heizen %d -> %d (%s)', $cur, $value, $why), KL_MESSAGE);
        } else {
            $this->LogMessage("Sollwert Heizen $value konnte nicht geschrieben werden", KL_ERROR);
        }
    }

    private function curve(float $ta): float
    {
        $t0 = $this->ReadPropertyFloat('TaCold');
        $r0 = $this->ReadPropertyFloat('RlCold');
        $t1 = $this->ReadPropertyFloat('TaWarm');
        $r1 = $this->ReadPropertyFloat('RlWarm');
        if ($t1 <= $t0) {
            return $r0;
        }
        $x = max(0.0, min(1.0, ($ta - $t0) / ($t1 - $t0)));
        return $r0 + ($r1 - $r0) * $x;
    }

    // =====================================================================
    // Schreibpuffer
    // =====================================================================

    private function queue(string $key, array $item): void
    {
        $this->pendingLocked(function (array &$d) use ($key, $item) {
            $item['tries']    = 0;
            $d['items'][$key] = $item;
            $d['last']        = microtime(true);
        });
        $delay = $this->ReadPropertyInteger('WriteDelay');
        if ($delay <= 0) {
            $this->busRun(false);
        } else {
            $this->SetTimerInterval('Flush', $delay * 1000);   // jede Aenderung startet neu
        }
    }

    private function pendingLoad(): array
    {
        $d = json_decode($this->ReadAttributeString('Pending'), true);
        if (!is_array($d)) {
            $d = [];
        }
        $d += ['last' => 0, 'items' => []];
        if (!is_array($d['items'])) {
            $d['items'] = [];
        }
        return $d;
    }

    private function pendingLocked(callable $fn)
    {
        $sem = 'AVHR_Pending_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 3000)) {
            $this->LogMessage('Schreibpuffer gesperrt - Aenderung verworfen', KL_WARNING);
            return null;
        }
        try {
            $d   = $this->pendingLoad();
            $res = $fn($d);
            $this->WriteAttributeString('Pending', json_encode($d));
            return $res;
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    private function pendingTakeRipe(): array
    {
        $delay = $this->ReadPropertyInteger('WriteDelay');
        $r     = $this->pendingLocked(function (array &$d) use ($delay) {
            if (empty($d['items']) || microtime(true) - $d['last'] < $delay - 0.5) {
                return [];
            }
            $items      = $d['items'];
            $d['items'] = [];
            return $items;
        });
        return $r ?? [];
    }

    private function pendingRequeue(array $failed): void
    {
        $max   = $this->ReadPropertyInteger('WriteRetries');
        $added = (bool) $this->pendingLocked(function (array &$d) use ($failed, $max) {
            $added = false;
            foreach ($failed as $key => $item) {
                $item['tries']++;
                if ($item['tries'] >= $max) {
                    $this->LogMessage("$key: nach {$item['tries']} Versuchen aufgegeben", KL_ERROR);
                    continue;
                }
                if (!isset($d['items'][$key])) {   // neuere Eingabe hat Vorrang
                    $d['items'][$key] = $item;
                    $added            = true;
                }
            }
            if ($added) {
                $d['last'] = microtime(true);
            }
            return $added;
        });
        if ($added) {
            $this->SetTimerInterval('Flush', max(5, $this->ReadPropertyInteger('WriteDelay')) * 1000);
        }
    }

    // =====================================================================
    // Modbus TCP
    // =====================================================================

    private function connect(): bool
    {
        if (is_resource($this->fp)) {
            @fclose($this->fp);
        }
        $t  = max(1, $this->ReadPropertyInteger('Timeout'));
        $fp = @fsockopen($this->ReadPropertyString('Host'), $this->ReadPropertyInteger('Port'), $errno, $errstr, $t);
        if (!$fp) {
            $this->SendDebug('Bus', "Verbindung fehlgeschlagen: $errstr ($errno)", 0);
            $this->fp = null;
            return false;
        }
        stream_set_timeout($fp, $t);
        $this->fp = $fp;
        usleep(200000);
        return true;
    }

    private function attempt(string $pdu, bool &$dead): ?string
    {
        static $tid = 0;
        $tid  = ($tid + 1) & 0xFFFF;
        $dead = false;

        if (@fwrite($this->fp, pack('nnn', $tid, 0, strlen($pdu)) . $pdu) === false) {
            $dead = true;
            return null;
        }
        $deadline = microtime(true) + 2.0;
        $head     = $this->readBytes(7, $deadline, $dead, true);
        if ($head === null) {
            return null;
        }
        $meta    = unpack('ntid/nproto/nlen', substr($head, 0, 6));
        $payload = $this->readBytes($meta['len'] - 1, $deadline, $dead, false);
        return $payload;
    }

    private function readBytes(int $need, float $deadline, bool &$dead, bool $eofIsDead): ?string
    {
        $buf = '';
        while (strlen($buf) < $need && microtime(true) < $deadline) {
            $c = @fread($this->fp, $need - strlen($buf));
            if ($c === false) {
                $dead = true;
                return null;
            }
            if ($c === '') {
                if ($eofIsDead && feof($this->fp)) {
                    $dead = true;
                    return null;
                }
                usleep(10000);
                continue;
            }
            $buf .= $c;
        }
        return strlen($buf) < $need ? null : $buf;
    }

    private function transact(string $pdu, string $ctx): ?string
    {
        if (!is_resource($this->fp)) {
            return null;
        }
        $dead    = false;
        $payload = $this->attempt($pdu, $dead);
        if ($payload === null && $dead) {
            $this->SendDebug('Bus', "Verbindung abgebrochen bei $ctx - neu aufbauen", 0);
            if (!$this->connect()) {
                return null;
            }
            $payload = $this->attempt($pdu, $dead);
        }
        if ($payload === null) {
            $this->SendDebug('Bus', "Keine/zu kurze Antwort bei $ctx", 0);
            return null;
        }
        if ((ord($payload[0]) & 0x80) !== 0) {
            $this->SendDebug('Bus', sprintf('Exception 0x%02X bei %s', ord($payload[1]), $ctx), 0);
            return null;
        }
        return $payload;
    }

    private function readBlock(int $start, int $count): ?array
    {
        $slave = $this->ReadPropertyInteger('SlaveID');
        $resp  = $this->transact(chr($slave) . chr(0x03) . pack('nn', $start, $count), sprintf('0x%04X', $start));
        if ($resp === null || strlen($resp) < 2 + $count * 2 || ord($resp[1]) < $count * 2) {
            return null;
        }
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[$start + $i] = (ord($resp[2 + $i * 2]) << 8) | ord($resp[3 + $i * 2]);
        }
        return $out;
    }

    private function readOne(int $addr): ?int
    {
        $r = $this->readBlock($addr, 1);
        return $r === null ? null : $r[$addr];
    }

    private function writeReg(int $addr, int $value): bool
    {
        $slave = $this->ReadPropertyInteger('SlaveID');
        return $this->transact(chr($slave) . chr(0x06) . pack('nn', $addr, $value & 0xFFFF),
            sprintf('Schreiben 0x%04X', $addr)) !== null;
    }

    // =====================================================================
    // Variablen / Profile
    // =====================================================================

    private function signed(int $v): int
    {
        return $v > 32767 ? $v - 65536 : $v;
    }

    private function applyDefs(array $defs, array $raw): void
    {
        foreach ($defs as [$ident, $name, $addr, $factor, $profile, $signed]) {
            if (!isset($raw[$addr]) || !$this->isActive($ident)) {
                continue;
            }
            $v = $signed ? $this->signed($raw[$addr]) : $raw[$addr];
            $this->SetValue($ident, $factor == 1 ? (int) $v : round($v * $factor, 3));
        }
    }

    private function paramIdent(int $nr): string
    {
        return sprintf('P%03d', $nr);
    }

    // =====================================================================
    // Auswahltabelle
    // =====================================================================

    /** Vom Heizregler benoetigt - bei aktivem Regler immer angelegt */
    private const CONTROL_REQUIRED = [
        'Mode', 'P02_HeatSet', 'C02_Ambient', 'C07_WaterIn', 'C08_WaterOut',
        'C11_DeltaT', 'C15_CompFreq', 'S4612_RunningMode', 'C31_BetriebsStatus',
    ];

    /** Vom Taupunktschutz benoetigt */
    private const DEW_REQUIRED = [
        'Mode', 'P03_CoolSet', 'C07_WaterIn', 'C08_WaterOut', 'C15_CompFreq', 'S4612_RunningMode',
    ];

    /** @var array|null Auswahl-Cache fuer diesen Aufruf */
    private $selCache = null;

    /** Alle verfuegbaren Datenpunkte mit Anzeige- und Variablendaten. */
    private function catalog(): array
    {
        $rows = [];
        $rows[] = [
            'Ident' => 'Mode', 'VarName' => 'Betriebsmodus', 'Group' => 'Steuerung',
            'Address' => '0x1001 (4098)', 'Range' => 'Modusliste', 'Type' => VARIABLETYPE_INTEGER,
            'Profile' => 'AVARMA.Mode', 'Pos' => 1, 'Writable' => true, 'Default' => true,
        ];
        $pos = 2;
        foreach (self::SETPOINTS as [$ident, $name, $reg, $profile, $min, $max]) {
            $rows[] = [
                'Ident' => $ident, 'VarName' => $name, 'Group' => 'Steuerung',
                'Address' => $this->addrText($reg), 'Range' => $min === null ? 'nur lesen' : "$min … $max",
                'Type' => VARIABLETYPE_INTEGER, 'Profile' => $profile, 'Pos' => $pos++,
                'Writable' => $min !== null, 'Default' => true,
            ];
        }
        $pos = 100;
        foreach ([['Betriebswerte', self::SENSORS], ['Statistik', self::STATS]] as [$group, $defs]) {
            foreach ($defs as [$ident, $name, $addr, $factor, $profile, $signed]) {
                $rows[] = [
                    'Ident' => $ident, 'VarName' => $name, 'Group' => $group,
                    'Address' => $this->addrText($addr), 'Range' => 'nur lesen',
                    'Type' => $factor == 1 ? VARIABLETYPE_INTEGER : VARIABLETYPE_FLOAT,
                    'Profile' => $profile, 'Pos' => $pos++, 'Writable' => false, 'Default' => true,
                ];
            }
        }
        foreach ([['Parameter', self::PARAMS, true], ['Parameter erweitert', self::PARAMS_EXT, false]] as [$group, $defs, $def]) {
            foreach ($defs as [$nr, $off, $div, $label, $min, $max]) {
                $rows[] = [
                    'Ident' => $this->paramIdent($nr), 'VarName' => sprintf('P%02d %s', $nr, $label), 'Group' => $group,
                    'Address' => $this->addrText(0x2000 + $off), 'Range' => $min === null ? 'nur lesen' : "$min … $max",
                    'Type' => $div == 1 ? VARIABLETYPE_INTEGER : VARIABLETYPE_FLOAT,
                    'Profile' => '', 'Pos' => 1000 + $nr, 'Writable' => $min !== null, 'Default' => $def,
                ];
            }
        }
        return $rows;
    }

    /** Drahtadresse hex + 1-basierte Dezimaladresse wie in der Doku */
    private function addrText(int $addr): string
    {
        return sprintf('0x%04X (%d)', $addr, $addr + 1);
    }

    /**
     * Gespeicherter Property-Inhalt: pro Zeile nur Active, Write, Ident.
     * Symcon speichert aus der Tabelle nur bearbeitbare Spalten bzw.
     * Spalten mit "save": true (hier Ident). Anzeigetexte kommen per
     * GetConfigurationForm aus "values".
     */
    private function defaultSelection(): array
    {
        $out = [];
        foreach ($this->catalog() as $r) {
            $out[] = $this->storedRow($r, $r['Default'], false);
        }
        return $out;
    }

    private function storedRow(array $r, bool $active, bool $write): array
    {
        return ['Active' => $active, 'Write' => $r['Writable'] ? $write : false, 'Ident' => $r['Ident']];
    }

    /** Ident => ['Active' => bool, 'Write' => bool]; neue Katalogeintraege mit Standardwert */
    private function selection(): array
    {
        if ($this->selCache !== null) {
            return $this->selCache;
        }
        $catalog = $this->catalog();
        $stored  = [];
        foreach (array_values(json_decode($this->ReadPropertyString('Selection'), true) ?: []) as $i => $row) {
            // Zeilen ohne Ident (aeltere Speicherung) ueber die Position zuordnen
            $ident = $row['Ident'] ?? ($catalog[$i]['Ident'] ?? null);
            if ($ident !== null) {
                $stored[$ident] = $row;
            }
        }
        $sel = [];
        foreach ($catalog as $r) {
            $s                 = $stored[$r['Ident']] ?? null;
            $sel[$r['Ident']] = [
                'Active' => $s === null ? $r['Default'] : (bool) ($s['Active'] ?? false),
                'Write'  => $r['Writable'] && $s !== null && (bool) ($s['Write'] ?? false),
            ];
        }
        return $this->selCache = $sel;
    }

    private function isActive(string $ident): bool
    {
        if ($this->ReadPropertyBoolean('EnableControl') && in_array($ident, self::CONTROL_REQUIRED, true)) {
            return true;
        }
        if ($this->ReadPropertyBoolean('EnableDewGuard') && in_array($ident, self::DEW_REQUIRED, true)) {
            return true;
        }
        return $this->selection()[$ident]['Active'] ?? false;
    }

    private function isWrite(string $ident): bool
    {
        return $this->selection()[$ident]['Write'] ?? false;
    }

    private function anyActive(array $paramDefs): bool
    {
        foreach ($paramDefs as $def) {
            if ($this->isActive($this->paramIdent($def[0]))) {
                return true;
            }
        }
        return false;
    }

    /** Anzeigetexte der Tabelle liefern; Haken kommen aus der gespeicherten Property. */
    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $sel  = $this->selection();
        $ctl  = $this->ReadPropertyBoolean('EnableControl');
        $dew  = $this->ReadPropertyBoolean('EnableDewGuard');
        $rows = [];
        foreach ($this->catalog() as $r) {
            $reqC = in_array($r['Ident'], self::CONTROL_REQUIRED, true);
            $reqD = in_array($r['Ident'], self::DEW_REQUIRED, true);
            $req  = $reqC || $reqD;
            $row = [
                'Active'  => $sel[$r['Ident']]['Active'],
                'Name'    => $r['VarName'],
                'Group'   => $r['Group'],
                'Address' => $r['Address'],
                'Range'   => $r['Range'],
                'Write'   => $sel[$r['Ident']]['Write'],
                'Note'    => $req ? 'Modul-Steuerung/Taupunktschutz: immer aktiv' : '',
                'Ident'   => $r['Ident'],
            ];
            if (($reqC && $ctl) || ($reqD && $dew)) {
                $row['rowColor'] = '#DFF0D8';
            }
            $rows[] = $row;
        }
        $this->injectValues($form['elements'], 'Selection', $rows);
        $this->injectValues($form['actions'], 'ReferenceList', $this->referenceRows());
        return json_encode($form);
    }

    /** Tabelle Sollstand/Ist fuer das Formular */
    private function referenceRows(): array
    {
        $ref  = $this->reference();
        $is   = $this->lastSettings();
        $rows = [];
        foreach ($ref as $reg => $raw) {
            $known = isset($is[$reg]);
            $diff  = $known && $is[$reg] !== $raw;
            $row   = [
                'Register' => sprintf('0x%04X', $reg),
                'Name'     => $this->regLabel($reg),
                'Soll'     => $this->regValue($reg, $raw),
                'Ist'      => $known ? $this->regValue($reg, $is[$reg]) : '-',
                'Status'   => $known ? ($diff ? 'abweichend' : 'ok') : 'noch nicht gelesen',
                'editable' => $reg < 0x2000 || $this->regRange($reg)[0] !== null,
            ];
            if ($diff) {
                $row['rowColor'] = '#F2DEDE';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function injectValues(array &$elements, string $name, array $values): void
    {
        foreach ($elements as &$el) {
            if (($el['name'] ?? '') === $name) {
                $el['values'] = $values;
            }
            if (isset($el['items']) && is_array($el['items'])) {
                $this->injectValues($el['items'], $name, $values);
            }
        }
    }

    /**
     * Gespeicherte Tabelle mit dem Katalog abgleichen (neue/entfernte
     * Datenpunkte nach einem Modulupdate). Die Tabelle wird von Symcon aus
     * der Property gefuellt - deshalb wird sie hier und NICHT per
     * GetConfigurationForm befuellt (sonst speichert Symcon Aenderungen nicht).
     * Liefert true, wenn die Property angepasst und neu uebernommen wurde.
     */
    private function normalizeSelection(): bool
    {
        $stored = array_values(json_decode($this->ReadPropertyString('Selection'), true) ?: []);
        $have   = array_map(function ($row) {
            return $row['Ident'] ?? null;
        }, $stored);
        $want   = array_column($this->catalog(), 'Ident');
        if ($have === $want) {
            return false;
        }
        $sel  = $this->selection();
        $rows = [];
        foreach ($this->catalog() as $r) {
            $rows[] = $this->storedRow($r, $sel[$r['Ident']]['Active'], $sel[$r['Ident']]['Write']);
        }
        IPS_SetProperty($this->InstanceID, 'Selection', json_encode($rows));
        IPS_ApplyChanges($this->InstanceID);
        return true;
    }

    private function findParam(int $nr): ?array
    {
        foreach (array_merge(self::PARAMS, self::PARAMS_EXT) as $def) {
            if ($def[0] === $nr) {
                return $def;
            }
        }
        return null;
    }

    private function applyParams(array $defs, array $raw, array $skip): void
    {
        foreach ($defs as $def) {
            [$nr, $off, $div] = $def;
            $addr  = 0x2000 + $off;
            $ident = $this->paramIdent($nr);
            if (!isset($raw[$addr]) || in_array($ident, $skip, true) || !$this->isActive($ident)) {
                continue;
            }
            $v = $this->signed($raw[$addr]);
            $this->SetValue($ident, $div == 1 ? $v : round($v / $div, 3));
        }
    }

    private function matchMode(int $bits, ?int $otc): ?int
    {
        foreach (self::MODES as $value => [$label, $mBits, $mOtc]) {
            if ($mBits === $bits && ($otc === null || $mOtc === $otc)) {
                return $value;
            }
        }
        foreach (self::MODES as $value => [$label, $mBits, $mOtc]) {
            if ($mBits === $bits) {
                return $value;
            }
        }
        return null;
    }

    private function ensureProfiles(): void
    {
        $simple = [
            'AVARMA.Temp'    => [2, ' °C',    1],
            'AVARMA.TempInt' => [1, ' °C',    0],
            'AVARMA.Flow'    => [2, ' l/min', 1],
            'AVARMA.Press'   => [2, ' MPa',   2],
            'AVARMA.Freq'    => [1, ' Hz',    0],
            'AVARMA.Rpm'     => [1, ' rpm',   0],
            'AVARMA.Amp'     => [2, ' A',     1],
            'AVARMA.VoltInt' => [1, ' V',     0],
            'AVARMA.Percent' => [1, ' %',     0],
        ];
        foreach ($simple as $name => [$type, $suffix, $digits]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, $type);
                IPS_SetVariableProfileText($name, '', $suffix);
                if ($type == 2) {
                    IPS_SetVariableProfileDigits($name, $digits);
                }
            }
        }
        foreach ([['AVARMA.CoolSet', 7, 25], ['AVARMA.HeatSet', 10, 75]] as [$name, $min, $max]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 1);
            }
            IPS_SetVariableProfileText($name, '', ' °C');
            IPS_SetVariableProfileValues($name, $min, $max, 1);
        }
        $assoc = [
            'AVARMA.OnOff'   => [0 => 'Aus', 1 => 'Ein'],
            'AVARMA.RunMode' => [0 => 'Aus', 1 => 'Trinkwasser', 2 => 'Heizen', 4 => 'Kuehlen'],
            'AVARMA.Mode'    => array_map(function ($m) {
                return $m[0];
            }, self::MODES),
        ];
        foreach ($assoc as $name => $list) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 1);
            }
            foreach ($list as $v => $t) {
                IPS_SetVariableProfileAssociation($name, $v, $t, '', -1);
            }
        }
    }
}
