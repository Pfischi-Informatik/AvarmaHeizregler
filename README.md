# Avarma Heizregler - IP-Symcon Modul

Liest und steuert eine Hofman-Avarma-Waermepumpe ueber Modbus TCP und bringt
optional einen eigenen Heizregler mit, der den Heiz-Sollwert (P02) nach einer
Ruecklauf-Kennlinie fuehrt und Takten verhindert. Ersetzt das fruehere Skript
`avarma_modbus.php`.

Benoetigt **IP-Symcon >= 6.0** und ein Modbus-TCP-Gateway an der Waermepumpe
(z.B. RS485-zu-WLAN/LAN, Standard-Port 8899).

## Installation

1. In Symcon: Modulverwaltung (Kern-Instanzen -> Modules) -> `+` ->
   `https://github.com/Pfischi-Informatik/AvarmaHeizregler`
2. Alternativ das Repository nach `<Symcon>/modules/AvarmaHeizregler/` kopieren
   und den Symcon-Dienst neu starten.
3. Instanz anlegen: `AvarmaHeizregler` (Hersteller: Hofman).
4. Gateway-IP, Port und Slave-ID (P108 an der Waermepumpe) eintragen, uebernehmen.
5. **Jetzt abfragen** druecken; die Variable "Verbindung OK" muss an sein.

Wichtig: Pro Instanz gibt es genau eine TCP-Verbindung gleichzeitig. Das alte
Skript darf nicht mehr parallel zyklisch laufen.

## Funktionen

Alle Funktionen werden in der Instanzkonfiguration einzeln eingeschaltet.

| Funktion | Einstellung | Standard |
|---|---|---|
| Betriebswerte zyklisch lesen (Temperaturen, Druecke, Frequenzen, Status) | Abfrage aktiv, Abfrageintervall | an, 30 s |
| Systemparameter P00-P115 und erweiterte P116-P136 lesen | Parameter-Leseintervall | 600 s |
| Parameter schreiben, mit Bereichspruefung | Hauptschalter + Haken "Schreiben" pro Datenpunkt | aus |
| Modul-Steuerung Heizen (umschaltbar gegen WP-Firmware) | Modul-Steuerung verfuegbar + Variable "Steuerung durch Modul" | aus |
| Taupunktschutz Kuehlen | Taupunktschutz beim Kuehlen + Raumfuehler | aus |

### Datenpunkte waehlen

Unter "Datenpunkte" stehen alle bekannten Register mit Gruppe, Adresse und
Wertebereich. **Aktiv** legt die Variable an. Abwaehlen loescht sie samt
Archivdaten. **Schreiben** erlaubt das Aendern aus Symcon, nur bei Parametern
mit Wertebereich. Datenpunkte, die der Heizregler braucht, werden bei
eingeschaltetem Regler immer angelegt.

### Schreiben

Eine Aenderung wird sofort angezeigt und erst nach der Schreibverzoegerung
(Standard 5 s nach der **letzten** Aenderung) in einem Durchgang geschrieben,
mit bis zu 3 Versuchen. Danach wird zurueckgelesen; eine Abweichung landet im
Log. Beim Wechsel des Betriebsmodus wird P01 auf Wunsch mitgeschrieben.

WP Ein/Aus, Betriebsmodus und die Sollwerte Heizen, Kuehlen und Trinkwasser
sind immer schaltbar; der Hauptschalter gilt nur fuer die Systemparameter P..
Ist der Heizregler aktiv, ueberschreibt er "Sollwert Heizen" beim naechsten Lauf.

Betriebsmodi: Trinkwasser, Heizen, Trinkwasser + Heizen, Kuehlen,
Trinkwasser + Kuehlen, OTC, Trinkwasser + OTC.

## Modul-Steuerung Heizen

Freiwillig: Die Variable **"Steuerung durch Modul (aus = WP-Firmware)"**
schaltet um, auch in der Visualisierung. Aus = die WP regelt selbst (z.B.
OTC), das Modul liest nur.

Beim Einschalten stellt das Modul OTC auf den gleichwertigen Modus mit festem
Sollwert um (Trinkwasser + OTC -> Trinkwasser + Heizen, OTC -> Heizen) und
merkt sich den alten Modus. Beim Ausschalten stellt es ihn wieder her. Beide
Wechsel landen im Sollstand.

Laeuft nur im Modus "Heizen" oder "Trinkwasser + Heizen", nicht bei aktivem
Raumthermostat (P67 = 1), pausiert waehrend Trinkwasser und Abtauen (plus
5 min danach).

1. **Ziel-Ruecklauf** aus einer Geraden zwischen zwei Punkten der
   Aussentemperatur (1-h-Mittel), plus Parallelverschiebung.
   Standard: -10 °C -> 30 °C, 15 °C -> 23 °C.
2. **Ziel-Vorlauf** = Ziel-Ruecklauf + gelernte Spreizung + Raumkorrektur,
   begrenzt auf 24-38 °C. Die Spreizung lernt der Regler im Betrieb; bis dahin
   gilt der Ersatzwert (4 K).
3. **Raumkorrektur** (optional, mit Raumtemperatur-Variable): alle 15 min um
   0,5 K Richtung Raum-Ziel (22 °C), hoechstens ±3 K.
4. **Tieflauf-Fuehrung P02**: Die Firmware drosselt erst, wenn der Vorlauf
   den Sollwert erreicht, und schaltet ca. 1 K darueber ab (aus Messdaten,
   nicht vom Hersteller bestaetigt). Verdichter aus -> Sollwert auf Ziel.
   Laeuft er, steht der Sollwert knapp unter dem Vorlauf: die WP bleibt
   gedrosselt (bis P46) statt abzuschalten. Hoechstens bis Ziel + 2 K, dann
   darf sie abschalten. Liegt der Ruecklauf laenger als 30 min mehr als 3 K
   unter dem Ziel, gibt das Modul die volle Leistung frei (Sollwert = Ziel).
   Geschrieben wird hoechstens alle 120 s, Anheben gegen drohendes Abschalten
   sofort. Mit Modul-Steuerung eine kleinere Hysterese P06 (3-4 K) waehlen.
5. **Taktsperre**: 2 Verdichterstarts innerhalb von 45 min (ohne
   Trinkwasser) -> 120 min Pause mit Sollwert 20 °C. Ein laufender Zyklus
   darf zu Ende laufen. Aufheben per Button **Taktsperre aufheben**.
6. **Heizgrenze**: ab 16 °C (1-h-Mittel) Sollwert 20 °C, wieder frei bei
   1 K darunter.

Was der Regler gerade tut, steht in der Variable "Heizregler Status".
Weitere Variablen: Aussentemperatur (1-h-Mittel), Ziel Ruecklauf, Ziel
Vorlauf, Spreizung, Raumkorrektur, Starts im Fenster, Taktsperre bis.

## Taupunktschutz Kuehlen

Eigener Schalter, wirkt im Modus "Kuehlen" / "Trinkwasser + Kuehlen" immer,
auch wenn die WP-Firmware regelt. Unter "Kuehlen: Taupunktschutz" Raumfuehler
als Paare Temperatur + Feuchte eintragen (z.B. KNX). Massgeblich ist der
hoechste Taupunkt (Magnus-Formel).

- Sollwert Kuehlen P03 = max(Wunsch, aufgerundet Taupunkt + 2 K)
- kein gueltiger Fuehlerwert (fehlt, aelter als 60 min, unplausibel) -> P03
  = 25 °C, Kuehlen praktisch gesperrt, Log + Push
- Vorlauf oder Ruecklauf bei laufender Kuehlung unter Taupunkt + 1 K ->
  P03 = 25 °C, Log + Push

Variablen: Taupunkt (hoechster Raum), Kuehlen: tiefster erlaubter Sollwert,
Taupunktschutz Status. Raeume ohne Feuchtefuehler sind nicht geschuetzt; ein
Bad treibt den Taupunkt nach dem Duschen hoch und gehoert eher nicht in die
Liste.

## Sollstand (Reset nach Stromausfall)

Die Avarma laedt nach einem Stromausfall teils die Werkseinstellungen
(beobachtet 2026-12-08: WP aus, Modus Heizen, P01-P08, P35, P45, P46,
P104-P106, P114 auf Werkswerten), obwohl P70 Netzausfall-Speicher = 1 ist.

- **Aktuellen Stand als Sollstand speichern**: liest 0x1000-0x1005 und
  P01-P115 (ohne P87) und merkt sie sich. Weicht die WP vom bisherigen
  Sollstand ab, wird nicht gespeichert und die Abweichungen werden
  angezeigt: sonst gingen in der Tabelle geaenderte, noch nicht
  zurueckgeschriebene Sollwerte verloren.
- **Abweichungen als Sollstand uebernehmen**: speichert trotzdem (mit
  Rueckfrage), z.B. nach einer gewollten Aenderung am Bedienteil.
- Bei jedem Parameter-Lesen wird verglichen. Abweichung: Variable
  "Parameter weichen vom Sollstand ab" (~Alert), Liste in
  "Parameter-Abweichungen", Fehler im Log und optional Push ueber die
  gewaehlte Kachel-Visualisierung (`VISU_PostNotification`) bzw. den
  WebFront (`WFC_PushNotification`). Gemeldet wird nur beim Wechsel.
- **Sollstand zurueckschreiben**: schreibt nur die abweichenden Register
  (Parameter, Modus, Sollwerte, Ein/Aus zuletzt) und liest zurueck.
  Dasselbe aus der Visu: Variable "Sollstand zurueckschreiben" einschalten,
  sie geht danach von selbst wieder aus (Ergebnis im Log).
- **Sollstand ansehen und bearbeiten** (Aktionen): Tabelle mit Soll, Ist
  und Status je Register, abweichende Zeilen rot. Spalte "Soll" ist
  editierbar und aendert nur den Sollstand, nicht die WP.
- Was das Modul selbst schreibt (Variablen, Heizregler), wird in den
  Sollstand uebernommen. Aenderungen am Bedienteil mit "Abweichungen als Sollstand
  uebernehmen" bestaetigen, sonst gelten sie als Abweichung.

Test ohne Symcon: `php -d zend.assertions=1 -d assert.exception=1 .test/reference.php`
und `.test/control.php` (Tieflauf-Fuehrung, Taupunkt).

## Funktionen fuer eigene Skripte

```php
AVHR_Update($id);                    // sofort lesen, ausstehende Aenderungen schreiben, regeln
AVHR_ReadParameters($id);            // Parameterblock sofort lesen
AVHR_WriteParameter($id, 45, 52);    // Parameter schreiben, hier P45 = 52
AVHR_ResetLock($id);                 // Taktsperre aufheben
AVHR_SaveReference($id);             // aktuellen WP-Stand als Sollstand merken (nicht bei Abweichung)
AVHR_SaveReferenceForce($id);        // dito, Abweichungen werden uebernommen
AVHR_RestoreReference($id);          // Abweichungen zuruecksetzen, Ein/Aus zuletzt
AVHR_SetReferenceValue($id, 0x202B, '60');  // Sollstand P45 = 60 (schreibt nicht an die WP)
```

`AVHR_WriteParameter` schreibt nur freigegebene Parameter (Hauptschalter +
Haken "Schreiben") innerhalb ihres Wertebereichs.

## Adressen

Die Adressen sind Drahtadressen (nullbasiert): die Spalte "Decimal+1" der
Hofman-Registerdoku minus 1, z.B. P58 = 8249 -> 0x2038.
