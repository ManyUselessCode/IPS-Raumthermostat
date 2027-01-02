<?php

declare(strict_types=1);

/**
 * Ein Raumthermostat je Raum.
 * Der Raumwert (Variable "Soll gemerkt") kommt mit Automatik aus dem Zeitplan (Tag/Nacht)
 * oder von Hand, ohne Automatik nur von Hand. Fenster, Heizen aus, Heizphase aus und
 * Urlaub haben Vorrang, "Soll" ist das Ergebnis. Regelt das Ventil als Zweipunktregler und überwacht den Temperaturfühler.
 * Heizphase, Frostschutz, Urlaub und Urlaubs-Soll kommen aus der Heizzentrale.
 * Der Zustand des Ventils kommt immer aus der Status-Variable, nie aus der Befehlsinstanz.
 * "Weitere Ventile" sind Heizkreise desselben Raums, sie folgen dem ersten Ventil.
 */
class Raumthermostat extends IPSModule
{
    private const ARCHIV_MODUL = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const ZENTRALE_MODUL = '{3581511F-55BB-4D47-A922-CEA2D4118A59}';

    // Darstellungen, GUIDs aus IPS_GetPresentations (Symcon 9.0)
    private const DARSTELLUNG_SCHALTER = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';
    private const DARSTELLUNG_REGLER = '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}';
    private const DARSTELLUNG_WERT = '{3319437D-7CDE-699D-750A-3C6A3841FA75}';
    private const DARSTELLUNG_AUFZAEHLUNG = '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}';

    // Aktionen des Wochenplans, IDs müssen ab 1 beginnen
    private const AKTION_NACHT = 1;
    private const AKTION_TAG = 2;
    private const AKTION_NAME = [self::AKTION_NACHT => 'Nacht', self::AKTION_TAG => 'Tag'];

    private const SOLL_MIN = 5.0;
    private const SOLL_MAX = 30.0;
    private const SOLL_SCHRITT = 0.1;
    private const FROST_VORGABE = 7.0;

    private const AUSFALL_NEIN = 0;         // Fühler meldet
    private const AUSFALL_JA = 1;           // Fühler ausgefallen, Heizen war schon aus
    private const AUSFALL_ABGESCHALTET = 2; // Fühler ausgefallen, das Modul hat Heizen abgeschaltet

    private const STATUS_FEHLER = 201;
    private const STATUS_KEINE_ZENTRALE = 202;
    private const BEFEHL_SPERRE_S = 15;     // so lange zählt eine Ventiländerung als eigene (Aktoren melden bis 8 s später)
    private const START_WARTEN_MS = 300000; // so lange wartet das Modul nach dem Start auf den Anstoß von außen
    private const START_STREUUNG_MS = 60000; // ohne Anstoß: zufällig verteilt, damit nicht alle Instanzen zugleich starten
    private const ANTWORT_WARTEN_MS = 5000; // Zeit für die Antworten auf die Leseanfragen

    private const ZENTRALE_IDENTS = ['Heizphase', 'Frostschutz', 'Urlaub', 'UrlaubSoll'];

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('ZentraleID', 0);
        $this->RegisterPropertyInteger('IstID', 0);
        $this->RegisterPropertyInteger('VentilSchaltenID', 0);
        $this->RegisterPropertyInteger('VentilStatusID', 0);
        $this->RegisterPropertyString('WeitereVentile', '[]');
        $this->RegisterPropertyFloat('Toleranz', 0.3);
        $this->RegisterPropertyInteger('FuehlerZeitgrenze', 30);
        $this->RegisterPropertyFloat('UrlaubSoll', 0);
        $this->RegisterPropertyString('Fenster', '[]');
        $this->RegisterPropertyInteger('FensterVerzoegerung', 2);

        $this->RegisterTimer('Start', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'StartSchritt\', 0);');
        $this->RegisterTimer('Fuehler', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'FuehlerAusgefallen\', 0);');
        $this->RegisterTimer('Fenster', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'FensterPruefen\', 0);');

        $regler = [
            'PRESENTATION' => self::DARSTELLUNG_REGLER,
            'MIN'          => self::SOLL_MIN,
            'MAX'          => self::SOLL_MAX,
            'STEP_SIZE'    => self::SOLL_SCHRITT,
            'DIGITS'       => 1,
            'SUFFIX'       => ' °C'
        ];
        $this->RegisterVariableFloat('Soll', 'Soll', $regler + ['ICON' => 'temperature-half'], 2);
        $this->RegisterVariableFloat('Ist', 'Ist', [
            'PRESENTATION' => self::DARSTELLUNG_WERT,
            'DIGITS'       => 1,
            'SUFFIX'       => ' °C',
            'ICON'         => 'thermometer'
        ], 1);
        $this->RegisterVariableBoolean('Heizen', 'Heizen', [
            'PRESENTATION'   => self::DARSTELLUNG_SCHALTER,
            'ICON_TRUE'      => 'fire',
            'ICON_FALSE'     => 'fire',
            'USE_ICON_FALSE' => false,
            'USAGE_TYPE'     => 0
        ], 4);
        $this->RegisterVariableBoolean('Automatik', 'Zeitsteuerung', [
            'PRESENTATION'   => self::DARSTELLUNG_SCHALTER,
            'ICON_TRUE'      => 'calendar-clock',
            'ICON_FALSE'     => 'calendar-clock',
            'USE_ICON_FALSE' => false,
            'USAGE_TYPE'     => 0
        ], 5);
        $this->RegisterVariableBoolean('Ventil', 'Ventil Status', [
            'PRESENTATION' => self::DARSTELLUNG_AUFZAEHLUNG,
            'ICON'         => 'faucet',
            'OPTIONS'      => json_encode([
                ['Value' => false, 'Caption' => 'zu', 'IconActive' => false, 'IconValue' => ''],
                ['Value' => true, 'Caption' => 'offen', 'IconActive' => false, 'IconValue' => '']
            ])
        ], 3);
        $this->RegisterVariableFloat('SollTag', 'Soll Tag', $regler + ['ICON' => 'sun'], 6);
        $this->RegisterVariableFloat('SollNacht', 'Soll Nacht', $regler + ['ICON' => 'moon'], 7);
        $this->RegisterVariableString('Grund', 'Grund', '', 9);
        $this->RegisterVariableInteger('Fuehlerausfall', 'Fühlerausfall', '', 10);
        $this->RegisterVariableFloat('Sollabweichung', 'Sollabweichung', [
            'PRESENTATION' => self::DARSTELLUNG_WERT,
            'DIGITS'       => 1,
            'SUFFIX'       => ' K'
        ], 11);
        $this->RegisterVariableFloat('SollGemerkt', 'Soll gemerkt', [
            'PRESENTATION' => self::DARSTELLUNG_WERT,
            'DIGITS'       => 1,
            'SUFFIX'       => ' °C'
        ], 12);
        foreach (['Soll', 'Heizen', 'Automatik', 'SollTag', 'SollNacht'] as $ident) {
            $this->EnableAction($ident);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $sender => $nachrichten) {
            foreach ($nachrichten as $nachricht) {
                $this->UnregisterMessage($sender, $nachricht);
            }
        }
        foreach ($this->GetReferenceList() as $referenz) {
            $this->UnregisterReference($referenz);
        }
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->Einrichten();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELMESSAGE) {
            if ($Data[0] == KR_READY) {
                $this->Einrichten(true);
                $this->SetBuffer('StartSchritt', 'Lesen');
                $this->SetTimerInterval('Start', self::START_WARTEN_MS + random_int(0, self::START_STREUUNG_MS));
            }
            return;
        }
        if ($Message != VM_UPDATE || $this->GetStatus() != IS_ACTIVE) {
            return;
        }
        if ($SenderID == $this->ReadPropertyInteger('IstID')) {
            $this->IstGemeldet((float) $Data[0]); // jeder Messwert zählt, auch ein unveränderter
            return;
        }
        if (!$Data[1]) {
            return; // alles andere nur, wenn sich der Wert geändert hat
        }
        foreach ($this->Ventile() as $ventil) {
            if ($SenderID == $ventil['StatusID']) {
                $this->VentilGemeldet($ventil['Name'], (bool) $Data[0]);
                return;
            }
        }
        foreach ($this->Liste('Fenster') as $fenster) {
            if ($fenster['VariableID'] == $SenderID) {
                $this->FensterGeaendert((bool) $Data[0]);
                return;
            }
        }
        foreach (self::ZENTRALE_IDENTS as $ident) {
            if ($SenderID == $this->ZentraleVariable($ident)) {
                $this->SollBerechnen('Zentrale ' . $ident);
                return;
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Soll':
                $this->SollSetzen((float) $Value, 'App');
                break;
            case 'Heizen':
                $this->HeizenSetzen((bool) $Value, 'App');
                break;
            case 'Automatik':
                $this->AutomatikSetzen((bool) $Value, 'App');
                break;
            case 'SollTag':
            case 'SollNacht':
                $this->SetValue($Ident, $this->Begrenzen((float) $Value));
                if ($this->GetBuffer('Handwert') == '') { // ein Handwert gilt bis zum nächsten Schaltpunkt
                    $this->RaumwertAusZeitplan();
                }
                $this->SollBerechnen($Ident . ' geändert');
                break;
            case 'Zeitplan':
                if (!$this->GetValue('Automatik')) {
                    break;
                }
                $aktion = (int) $Value;
                $this->RaumwertAusZeitplan();
                $this->SollBerechnen('Zeitplan ' . (self::AKTION_NAME[$aktion] ?? (string) $aktion));
                break;
            case 'Startzustand':
                $this->Startzustand();
                break;
            case 'StartSchritt':
                $this->StartSchritt();
                break;
            case 'FuehlerAusgefallen':
                $this->FuehlerAusgefallen();
                break;
            case 'FensterPruefen':
                $this->SetTimerInterval('Fenster', 0);
                $this->SollBerechnen('Fenster');
                break;
            default:
                throw new Exception('Unbekannter Ident: ' . $Ident);
        }
    }

    /**
     * Setzt den Sollwert aus einem Skript. Er gilt wie ein Soll aus der App mit Automatik
     * bis zum nächsten Schaltpunkt oder Neustart, ohne Automatik dauerhaft.
     */
    public function SetzeSoll(float $Soll, string $Grund): void
    {
        $this->SollSetzen($Soll, $Grund);
    }

    /**
     * Rechnet Soll und Ventil neu, zum Beispiel nach Änderungen am Zeitplan.
     * Mit Automatik gilt danach der Zeitplan, ein Handwert endet.
     */
    public function Aktualisieren(): void
    {
        $this->RaumwertAusZeitplan();
        $this->SollBerechnen('Aktualisieren');
    }

    /**
     * Beim Start ($start) wartet das Modul mit Rechnen und Schalten auf die vom Bus
     * gelesenen Werte in StartSchritt, statt mit dem alten Stand zu schalten.
     */
    private function Einrichten(bool $start = false): void
    {
        $this->ZeitplanAnlegen();
        $this->AufzeichnungEinschalten();

        $ist = $this->ReadPropertyInteger('IstID');
        $schalten = $this->ReadPropertyInteger('VentilSchaltenID');
        $status = $this->ReadPropertyInteger('VentilStatusID');
        if ($ist == 0 || $schalten == 0 || $status == 0) {
            $this->TimerStoppen();
            $this->SetStatus(IS_INACTIVE);
            $this->SollabweichungSetzen();
            return;
        }
        $zentrale = $this->ReadPropertyInteger('ZentraleID');
        if (!$this->IstZentrale($zentrale)) {
            $this->TimerStoppen();
            $this->SetStatus(self::STATUS_KEINE_ZENTRALE);
            $this->SollabweichungSetzen();
            return;
        }
        $fehler = $this->Pruefen();
        if ($fehler != '') {
            $this->LogMessage($fehler, KL_ERROR);
            $this->TimerStoppen();
            $this->SetStatus(self::STATUS_FEHLER);
            $this->SollabweichungSetzen();
            return;
        }

        $this->RegisterMessage($ist, VM_UPDATE);
        $this->RegisterReference($ist);
        foreach ($this->Ventile() as $ventil) {
            $this->RegisterMessage($ventil['StatusID'], VM_UPDATE);
            $this->RegisterReference($ventil['SchaltenID']);
            $this->RegisterReference($ventil['StatusID']);
        }
        $this->RegisterReference($zentrale);
        foreach (self::ZENTRALE_IDENTS as $ident) {
            $this->RegisterMessage($this->ZentraleVariable($ident), VM_UPDATE);
        }
        foreach ($this->Liste('Fenster') as $fenster) {
            $this->RegisterMessage($fenster['VariableID'], VM_UPDATE);
            $this->RegisterReference($fenster['VariableID']);
        }

        // Vorgaben nur beim ersten Mal, danach gilt, was in der App eingestellt wurde
        $this->Vorgabe('SollTag', 21.0);
        $this->Vorgabe('SollNacht', 18.0);
        $this->Vorgabe('Heizen', true);
        $this->Vorgabe('Automatik', $this->ZeitplanAktiv());
        $soll = (float) $this->GetValue('Soll');
        $this->Vorgabe('SollGemerkt', $soll >= self::SOLL_MIN ? $soll : (float) $this->GetValue('SollTag'));
        $this->KachelOrdnen();
        $this->AutomatikAnwenden();

        $this->SetStatus(IS_ACTIVE);
        if (!$start) {
            $this->ZustandZeigen();
            $this->FuehlerTimerStarten();
            $this->FensterTimerFortsetzen();
            $this->RaumwertAusZeitplan();
            $this->SollBerechnen('Einstellungen übernommen');
        }
    }

    /**
     * Schaltet die Aufzeichnung im Archiv für alle Variablen der Instanz ein.
     * Was schon aufgezeichnet wird, bleibt unverändert. Ausgeschaltet wird nie.
     */
    private function AufzeichnungEinschalten(): void
    {
        $archive = IPS_GetInstanceListByModuleID(self::ARCHIV_MODUL);
        if (count($archive) == 0) {
            return;
        }
        $archiv = $archive[0];
        $geaendert = false;
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $kind) {
            if (!IPS_VariableExists($kind) || AC_GetLoggingStatus($archiv, $kind)) {
                continue;
            }
            AC_SetLoggingStatus($archiv, $kind, true);
            $geaendert = true;
        }
        if ($geaendert) {
            IPS_ApplyChanges($archiv);
        }
    }

    private function Pruefen(): string
    {
        $falsch = [];
        if (!IPS_VariableExists($this->ReadPropertyInteger('IstID'))) {
            $falsch[] = 'Ist-Temperatur ' . $this->ReadPropertyInteger('IstID');
        }
        foreach ($this->Ventile() as $ventil) {
            $zusatz = $ventil['Name'] == '' ? '' : ' (' . $ventil['Name'] . ')';
            if (!IPS_InstanceExists($ventil['SchaltenID'])) {
                $falsch[] = 'Ventil Schalten ' . $ventil['SchaltenID'] . $zusatz;
            }
            if (!IPS_VariableExists($ventil['StatusID'])) {
                $falsch[] = 'Ventil Status ' . $ventil['StatusID'] . $zusatz;
            }
        }
        foreach ($this->Liste('Fenster') as $fenster) {
            if (!IPS_VariableExists($fenster['VariableID'])) {
                $falsch[] = 'Fenster ' . $fenster['VariableID'];
            }
        }
        foreach (self::ZENTRALE_IDENTS as $ident) {
            if ($this->ZentraleVariable($ident) == 0) {
                $falsch[] = 'Zentrale ohne ' . $ident;
            }
        }
        return count($falsch) ? 'Ungültige IDs: ' . implode(', ', $falsch) : '';
    }

    /**
     * Ordnet die Variablen für die Kachel-Visualisierung, gleich in jedem Raum:
     * Ist, Soll, Ventil Status, Heizen, Zeitsteuerung (Ident Automatik); Soll Tag, Soll Nacht und Zeitplan nur mit
     * Zeitsteuerung (siehe AutomatikAnwenden), alles andere ist versteckt.
     * RegisterVariable ändert Name und Position bestehender Variablen nicht, deshalb hier.
     */
    private function KachelOrdnen(): void
    {
        $sichtbar = ['Ist' => 1, 'Soll' => 2, 'Ventil' => 3, 'Heizen' => 4, 'Automatik' => 5];
        foreach ($sichtbar as $ident => $position) {
            $id = $this->GetIDForIdent($ident);
            IPS_SetPosition($id, $position);
            IPS_SetHidden($id, false);
        }
        IPS_SetName($this->GetIDForIdent('Ventil'), 'Ventil Status');
        IPS_SetName($this->GetIDForIdent('Automatik'), 'Zeitsteuerung'); // hieß bis 1.4 "Automatik", der Ident bleibt
        foreach (['SollTag' => 6, 'SollNacht' => 7, 'Zeitplan' => 8] as $ident => $position) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false) {
                IPS_SetPosition($id, $position);
            }
        }
        foreach (['Grund', 'Fuehlerausfall', 'Sollabweichung', 'SollGemerkt'] as $ident) {
            IPS_SetHidden($this->GetIDForIdent($ident), true);
        }
    }

    /**
     * Zeigt Soll Tag, Soll Nacht und Zeitplan nur mit Automatik, und nur dann ist der
     * Zeitplan aktiv.
     */
    private function AutomatikAnwenden(): void
    {
        $an = (bool) $this->GetValue('Automatik');
        foreach (['SollTag', 'SollNacht', 'Zeitplan'] as $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false) {
                IPS_SetHidden($id, !$an);
            }
        }
        $id = @IPS_GetObjectIDByIdent('Zeitplan', $this->InstanceID);
        if ($id !== false && $this->ZeitplanAktiv() != $an) {
            IPS_SetEventActive($id, $an);
        }
    }

    private function ZeitplanAktiv(): bool
    {
        $id = @IPS_GetObjectIDByIdent('Zeitplan', $this->InstanceID);
        return $id !== false && IPS_GetEvent($id)['EventActive'];
    }

    /**
     * Legt den Wochenplan "Zeitplan" unter der Instanz an, mit den Aktionen Nacht und Tag.
     * Vorgabe: rund um die Uhr Tag. Jeder Wochentag hat eine eigene Gruppe, damit er sich in
     * App und WebFront einzeln ändern lässt. Jeder Schaltpunkt ruft RequestAction('Zeitplan') auf.
     * Er startet inaktiv, aktiv ist er nur mit Automatik.
     */
    private function ZeitplanAnlegen(): void
    {
        if (@IPS_GetObjectIDByIdent('Zeitplan', $this->InstanceID) !== false) {
            return;
        }
        $skript = 'IPS_RequestAction($_IPS[\'TARGET\'], \'Zeitplan\', $_IPS[\'ACTION\']);';
        $id = IPS_CreateEvent(2); // 2 = Wochenplan
        IPS_SetParent($id, $this->InstanceID);
        IPS_SetIdent($id, 'Zeitplan');
        IPS_SetName($id, 'Zeitplan');
        IPS_SetPosition($id, 8);
        IPS_SetEventScheduleAction($id, self::AKTION_NACHT, 'Nacht', 0x3F51B5, $skript);
        IPS_SetEventScheduleAction($id, self::AKTION_TAG, 'Tag', 0xFF9800, $skript);
        for ($tag = 0; $tag < 7; $tag++) { // Gruppe 0 = Montag (Bit 1) bis 6 = Sonntag (Bit 64)
            IPS_SetEventScheduleGroup($id, $tag, 1 << $tag);
            IPS_SetEventScheduleGroupPoint($id, $tag, 0, 0, 0, 0, self::AKTION_TAG); // 00:00 Tag, also rund um die Uhr
        }
        IPS_SetEventActive($id, false);
    }

    /**
     * Aktion des Wochenplans zur angegebenen Zeit, berechnet aus den Schaltpunkten:
     * Es gilt der letzte Schaltpunkt vor der Zeit, notfalls der letzte eines Vortags.
     */
    private function ZeitplanAktion(int $zeit): int
    {
        $id = @IPS_GetObjectIDByIdent('Zeitplan', $this->InstanceID);
        if ($id === false) {
            return self::AKTION_TAG;
        }
        $gruppen = IPS_GetEvent($id)['ScheduleGroups'];
        for ($zurueck = 0; $zurueck < 8; $zurueck++) {
            $tag = $zeit - $zurueck * 86400;
            $bit = 1 << ((int) date('N', $tag) - 1); // Montag = Bit 0
            $grenze = $zurueck == 0
                ? (int) date('G', $zeit) * 3600 + (int) date('i', $zeit) * 60 + (int) date('s', $zeit)
                : 86400;
            $beste = -1;
            $aktion = 0;
            foreach ($gruppen as $gruppe) {
                if (!($gruppe['Days'] & $bit)) {
                    continue;
                }
                foreach ($gruppe['Points'] as $punkt) {
                    $sekunde = $punkt['Start']['Hour'] * 3600 + $punkt['Start']['Minute'] * 60 + $punkt['Start']['Second'];
                    if ($sekunde <= $grenze && $sekunde > $beste) {
                        $beste = $sekunde;
                        $aktion = $punkt['ActionID'];
                    }
                }
            }
            if (isset(self::AKTION_NAME[$aktion])) {
                return $aktion;
            }
        }
        return self::AKTION_TAG;
    }

    /**
     * Mit Automatik: Der Zeitplan gibt den Raumwert vor, ein Handwert endet. Ohne Automatik
     * bleibt der Raumwert.
     */
    private function RaumwertAusZeitplan(): void
    {
        if ($this->GetStatus() != IS_ACTIVE || !$this->GetValue('Automatik')) {
            return;
        }
        $this->SetBuffer('Handwert', '');
        $this->SetValue('SollGemerkt', (float) $this->GetValue($this->ZeitplanAktion(time()) == self::AKTION_NACHT ? 'SollNacht' : 'SollTag'));
    }

    /**
     * Rechnet den Sollwert. Vorrang in dieser Reihenfolge: Fenster offen, Heizen aus,
     * Heizphase aus, Urlaub. Sonst gilt der Raumwert. Nie unter Frostschutz. Danach wird
     * geregelt. $hand: Der Raumwert wurde gerade von dieser Quelle gesetzt (App oder Skript).
     */
    private function SollBerechnen(string $ausloeser, string $hand = ''): void
    {
        if ($this->GetStatus() != IS_ACTIVE) {
            return;
        }
        $frost = (float) $this->ZentraleWert('Frostschutz', self::FROST_VORGABE);
        $vorrang = '';
        if ($this->FensterOffen()) {
            $ziel = $frost;
            $vorrang = 'Fenster offen';
        } elseif (!$this->GetValue('Heizen') && $this->GetValue('Fuehlerausfall') != self::AUSFALL_ABGESCHALTET) {
            $ziel = $frost;
            $vorrang = 'Heizen aus';
        } elseif (!$this->ZentraleWert('Heizphase', true)) {
            $ziel = $frost;
            $vorrang = 'Heizphase aus';
        } elseif ($this->ZentraleWert('Urlaub', false)) {
            $eigen = $this->ReadPropertyFloat('UrlaubSoll');
            $ziel = $eigen > 0 ? $eigen : (float) $this->ZentraleWert('UrlaubSoll', $frost);
            $vorrang = 'Urlaub';
        } else {
            $ziel = (float) $this->GetValue('SollGemerkt');
        }
        $grund = $vorrang;
        if ($vorrang == '') {
            if ($hand != '') {
                $grund = $hand;
            } elseif ($this->GetValue('Automatik') && $this->GetBuffer('Handwert') == '') {
                $grund = 'Zeitplan ' . self::AKTION_NAME[$this->ZeitplanAktion(time())];
            } else {
                $grund = 'gemerkter Wert';
            }
        }
        if ($ziel < $frost) {
            $ziel = $frost;
            $grund .= ', angehoben auf Frostschutz';
        }
        $ziel = $this->Begrenzen($ziel);
        $this->SendDebug('Soll', $ausloeser . ': ' . $this->Temperatur($ziel) . ' (' . $grund . ')', 0);
        if ($hand != '' && $vorrang != '') {
            $this->Grund('Soll gemerkt ' . $this->Temperatur((float) $this->GetValue('SollGemerkt')) . ': ' . $hand . ', zurzeit ' . $vorrang);
        }
        $geaendert = abs($ziel - $this->GetValue('Soll')) >= self::SOLL_SCHRITT / 2;
        if ($geaendert || $hand != '') {
            $this->SetValue('Soll', $ziel); // nach einer Bedienung immer, damit die App den geltenden Wert zeigt
        }
        if ($geaendert || ($hand != '' && $vorrang == '')) {
            $this->Grund('Soll ' . $this->Temperatur($ziel) . ': ' . $grund);
        }
        $this->Regeln();
    }

    private function Regeln(): void
    {
        $this->VentilRegeln();
        $this->SollabweichungSetzen();
    }

    /**
     * Zweipunktregler: Ventil auf, wenn Ist unter Soll minus Toleranz fällt, zu, wenn Ist
     * über Soll plus Toleranz steigt. Ein Befehl geht nur, wenn der Status abweicht.
     * Im Sollbereich gleichen sich weitere Ventile an das erste an, aber nicht, solange
     * die Meldungen zum letzten Befehl noch ausstehen können.
     */
    private function VentilRegeln(): void
    {
        if ($this->GetStatus() != IS_ACTIVE) {
            return;
        }
        if ($this->GetValue('Fuehlerausfall') != self::AUSFALL_NEIN) {
            if ($this->VentilOffen()) {
                $this->VentilSchalten(false, 'Ventil zu: Fühler ausgefallen');
            }
            return;
        }
        $ist = (float) GetValue($this->ReadPropertyInteger('IstID'));
        $soll = (float) $this->GetValue('Soll');
        $toleranz = $this->ReadPropertyFloat('Toleranz');
        if ($ist < $soll - $toleranz) {
            if (count($this->VentileAbweichend(true)) > 0) {
                $this->VentilSchalten(true, 'Ventil auf: ' . $this->Temperatur($ist) . ' < ' . $this->Temperatur($soll - $toleranz));
            }
        } elseif ($ist > $soll + $toleranz) {
            if (count($this->VentileAbweichend(false)) > 0) {
                $this->VentilSchalten(false, 'Ventil zu: ' . $this->Temperatur($ist) . ' > ' . $this->Temperatur($soll + $toleranz));
            }
        } elseif (time() - (int) $this->GetBuffer('Befehl') > self::BEFEHL_SPERRE_S) {
            $erstes = GetValueBoolean($this->ReadPropertyInteger('VentilStatusID'));
            $namen = array_column($this->VentileAbweichend($erstes), 'Name');
            if (count($namen) > 0) {
                $this->VentilSchalten($erstes, 'Ventil ' . implode(', ', $namen) . ($erstes ? ' auf' : ' zu') . ': folgt dem ersten Ventil');
            }
        }
    }

    /**
     * Schreibt die Sollabweichung, die die Heizung über die Melde-Skripte bekommt
     * (Ist minus Soll, negativ = Bedarf). Bei Fühlerausfall oder inaktiver Instanz fordert
     * der Raum nichts an (0).
     */
    private function SollabweichungSetzen(): void
    {
        $wert = 0.0;
        if ($this->GetStatus() == IS_ACTIVE && $this->GetValue('Fuehlerausfall') == self::AUSFALL_NEIN) {
            $wert = $this->Sollabweichung(
                (float) GetValue($this->ReadPropertyInteger('IstID')),
                (float) $this->GetValue('Soll'),
                $this->ReadPropertyFloat('Toleranz'),
                $this->VentilOffen()
            );
        }
        $this->SetValue('Sollabweichung', $wert);
    }

    /**
     * Sollbereich wie beim Zweipunktregler: Soll minus Toleranz bis Soll plus Toleranz.
     * Außerhalb Ist minus Soll. Im Sollbereich mit offenem Ventil Ist minus obere Grenze
     * (negativ, die Pumpe läuft, bis das Ventil schließt), mit geschlossenem Ventil 0.
     */
    private function Sollabweichung(float $ist, float $soll, float $toleranz, bool $offen): float
    {
        if ($ist < $soll - $toleranz || $ist > $soll + $toleranz) {
            $wert = $ist - $soll;
        } elseif ($offen) {
            $wert = $ist - ($soll + $toleranz);
        } else {
            $wert = 0.0;
        }
        $wert = round($wert, 2);
        return $wert == 0 ? 0.0 : $wert; // keine -0
    }

    private function SollSetzen(float $soll, string $ausloeser): void
    {
        $soll = $this->Begrenzen($soll);
        $this->SetValue('SollGemerkt', $soll);
        if ($this->GetStatus() != IS_ACTIVE) {
            $this->SetValue('Soll', $soll);
            $this->Grund('Soll ' . $this->Temperatur($soll) . ': ' . $ausloeser);
            return;
        }
        $this->SetBuffer('Handwert', $this->GetValue('Automatik') ? '1' : '');
        $this->SollBerechnen('Soll gesetzt', $ausloeser != '' ? $ausloeser : 'Skript');
    }

    private function AutomatikSetzen(bool $an, string $ausloeser): void
    {
        if ($an == $this->GetValue('Automatik')) {
            return;
        }
        $this->SetValue('Automatik', $an);
        $this->SetBuffer('Handwert', '');
        $this->Grund('Zeitsteuerung ' . ($an ? 'an' : 'aus') . ': ' . $ausloeser);
        $this->AutomatikAnwenden();
        $this->RaumwertAusZeitplan();
        $this->SollBerechnen('Zeitsteuerung');
    }

    private function HeizenSetzen(bool $an, string $ausloeser): void
    {
        $this->SetValue('Heizen', $an);
        if ($an && $this->GetValue('Fuehlerausfall') == self::AUSFALL_ABGESCHALTET) {
            // von Hand wieder an: dann nicht noch einmal automatisch einschalten
            $this->SetValue('Fuehlerausfall', self::AUSFALL_JA);
        }
        $this->Grund('Heizen ' . ($an ? 'an' : 'aus') . ': ' . $ausloeser);
        $this->SollBerechnen('Heizen');
    }

    private function IstGemeldet(float $wert): void
    {
        $this->SetValue('Ist', $wert);
        if ($this->GetValue('Fuehlerausfall') != self::AUSFALL_NEIN) {
            $this->FuehlerErholt();
        }
        $this->FuehlerTimerStarten();
        $this->Regeln();
    }

    private function VentilGemeldet(string $name, bool $offen): void
    {
        $this->SetValue('Ventil', $this->VentilOffen());
        if (time() - (int) $this->GetBuffer('Befehl') > self::BEFEHL_SPERRE_S) {
            $this->Grund('Ventil ' . ($name == '' ? '' : $name . ' ') . ($offen ? 'offen' : 'zu') . ': von Extern');
        }
        $this->SollabweichungSetzen();
    }

    private function FensterGeaendert(bool $offen): void
    {
        $verzoegerung = $this->ReadPropertyInteger('FensterVerzoegerung') * 60;
        if ($offen && $verzoegerung > 0) {
            // erst nach der Verzögerung zählt das Fenster als offen
            $this->SetTimerInterval('Fenster', $verzoegerung * 1000 + 500);
            return;
        }
        $this->SollBerechnen('Fenster ' . ($offen ? 'offen' : 'zu'));
    }

    private function FensterOffen(): bool
    {
        $verzoegerung = $this->ReadPropertyInteger('FensterVerzoegerung') * 60;
        foreach ($this->Liste('Fenster') as $fenster) {
            $id = $fenster['VariableID'];
            if (IPS_VariableExists($id) && GetValueBoolean($id)
                && time() - IPS_GetVariable($id)['VariableChanged'] >= $verzoegerung) {
                return true;
            }
        }
        return false;
    }

    /**
     * Setzt eine noch laufende Verzögerung fort, sonst bliebe ein kurz vor dem Neustart
     * geöffnetes Fenster unbemerkt.
     */
    private function FensterTimerFortsetzen(): void
    {
        $verzoegerung = $this->ReadPropertyInteger('FensterVerzoegerung') * 60;
        $reste = [];
        foreach ($this->Liste('Fenster') as $fenster) {
            $id = $fenster['VariableID'];
            if (IPS_VariableExists($id) && GetValueBoolean($id)) {
                $rest = $verzoegerung - (time() - IPS_GetVariable($id)['VariableChanged']);
                if ($rest > 0) {
                    $reste[] = $rest;
                }
            }
        }
        $this->SetTimerInterval('Fenster', count($reste) ? min($reste) * 1000 + 500 : 0);
    }

    /**
     * Startet die Frist für den Fühler neu, gerechnet ab dem letzten Messwert.
     * So gilt die Frist auch über einen Neustart hinweg.
     */
    private function FuehlerTimerStarten(): void
    {
        $zuletzt = IPS_GetVariable($this->ReadPropertyInteger('IstID'))['VariableUpdated'];
        $rest = $this->ReadPropertyInteger('FuehlerZeitgrenze') * 60 - (time() - $zuletzt);
        if ($rest <= 0) {
            $this->FuehlerAusgefallen();
        } else {
            $this->SetTimerInterval('Fuehler', $rest * 1000);
        }
    }

    private function FuehlerAusgefallen(): void
    {
        $this->SetTimerInterval('Fuehler', 0);
        if ($this->GetValue('Fuehlerausfall') != self::AUSFALL_NEIN) {
            return; // schon gemeldet
        }
        $raum = $this->Raumname();
        if ($this->GetValue('Heizen')) {
            $this->SetValue('Fuehlerausfall', self::AUSFALL_ABGESCHALTET);
            $this->SetValue('Heizen', false);
            $this->Grund('Heizen aus: Fühler ausgefallen');
            $this->Push('Der Temperaturfühler im Raum ' . $raum . ' ist ausgefallen – Heizen aus, Ventil zu.');
        } else {
            $this->SetValue('Fuehlerausfall', self::AUSFALL_JA);
            $this->Grund('Fühler ausgefallen');
            $this->Push('Der Temperaturfühler im Raum ' . $raum . ' ist ausgefallen.');
        }
        if ($this->VentilOffen()) {
            $this->VentilSchalten(false, 'Ventil zu: Fühler ausgefallen');
        }
        $this->SollabweichungSetzen();
    }

    private function FuehlerErholt(): void
    {
        $abgeschaltet = $this->GetValue('Fuehlerausfall') == self::AUSFALL_ABGESCHALTET;
        $this->SetValue('Fuehlerausfall', self::AUSFALL_NEIN);
        $raum = $this->Raumname();
        if ($abgeschaltet && !$this->GetValue('Heizen')) {
            $this->SetValue('Heizen', true);
            $this->Grund('Heizen an: Fühler meldet wieder');
            $this->Push('Der Temperaturfühler im Raum ' . $raum . ' meldet wieder – Heizen an.');
        } else {
            $this->Grund('Fühler meldet wieder');
            $this->Push('Der Temperaturfühler im Raum ' . $raum . ' meldet wieder.');
        }
    }

    private function VentilSchalten(bool $offen, string $grund): void
    {
        $this->SetBuffer('Befehl', (string) time());
        $this->Grund($grund);
        foreach ($this->VentileAbweichend($offen) as $ventil) {
            if (!@KNX_WriteDPT1($ventil['SchaltenID'], $offen)) {
                $this->LogMessage('Ventil schalten fehlgeschlagen: ' . $ventil['SchaltenID'], KL_ERROR);
            }
        }
    }

    /**
     * Anstoß von außen nach dem Start, wenn die Zustände schon vom Bus gelesen sind: gleich prüfen,
     * ohne selbst zu lesen. Wirkt einmal je Start, sonst bleibt er ohne Folgen.
     */
    private function Startzustand(): void
    {
        if ($this->GetBuffer('StartSchritt') != '') {
            $this->SetBuffer('StartSchritt', 'Pruefen');
            $this->StartSchritt();
        }
    }

    private function StartSchritt(): void
    {
        if ($this->GetBuffer('StartSchritt') == 'Lesen') {
            $this->SetBuffer('StartSchritt', 'Pruefen');
            $this->SetTimerInterval('Start', self::ANTWORT_WARTEN_MS);
            if ($this->GetStatus() == IS_ACTIVE) {
                foreach ($this->Ventile() as $ventil) {
                    $this->StatusAnfragen($ventil['StatusID']);
                }
                $this->StatusAnfragen($this->ReadPropertyInteger('IstID'));
            }
            return;
        }

        $this->SetTimerInterval('Start', 0);
        $this->SetBuffer('StartSchritt', '');
        if ($this->GetStatus() != IS_ACTIVE) {
            return;
        }
        $this->ZustandZeigen();
        $this->FuehlerTimerStarten();
        $this->FensterTimerFortsetzen();
        $this->RaumwertAusZeitplan();
        $this->SollBerechnen('Start');
    }

    private function StatusAnfragen(int $variable): void
    {
        $instanz = IPS_GetParent($variable);
        if (IPS_InstanceExists($instanz) && function_exists('KNX_RequestStatus')) {
            @KNX_RequestStatus($instanz);
            IPS_Sleep(200);
        }
    }

    private function ZustandZeigen(): void
    {
        $this->SetValue('Ist', (float) GetValue($this->ReadPropertyInteger('IstID')));
        $this->SetValue('Ventil', $this->VentilOffen());
    }

    private function Push(string $text): void
    {
        $zentrale = $this->ReadPropertyInteger('ZentraleID');
        if ($this->IstZentrale($zentrale)) {
            @HEIZZENTRALE_Push($zentrale, 'Heizung', $text);
        }
        $this->LogMessage($text, KL_NOTIFY);
    }

    /**
     * Name des Raums für Nachrichten: der Raumordner über dem Ordner "Logik", auch
     * wenn die Instanz in einem Unterordner von "Logik" liegt. Ohne "Logik" der
     * Ordner über der Instanz.
     */
    private function Raumname(): string
    {
        $id = IPS_GetParent($this->InstanceID);
        while ($id > 0) {
            if (IPS_GetName($id) == 'Logik') {
                $raum = IPS_GetParent($id);
                return IPS_GetName($raum > 0 ? $raum : $id);
            }
            $id = IPS_GetParent($id);
        }
        $eltern = IPS_GetParent($this->InstanceID);
        return IPS_GetName($eltern > 0 ? $eltern : $this->InstanceID);
    }

    private function IstZentrale(int $id): bool
    {
        return $id > 0 && IPS_InstanceExists($id)
            && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] == self::ZENTRALE_MODUL;
    }

    private function ZentraleVariable(string $ident): int
    {
        $zentrale = $this->ReadPropertyInteger('ZentraleID');
        if ($zentrale == 0) {
            return 0;
        }
        $id = @IPS_GetObjectIDByIdent($ident, $zentrale);
        return $id === false ? 0 : $id;
    }

    private function ZentraleWert(string $ident, $vorgabe)
    {
        $id = $this->ZentraleVariable($ident);
        return $id > 0 ? GetValue($id) : $vorgabe;
    }

    /**
     * Alle Ventile des Raums, das erste (ohne Namen) führt.
     */
    private function Ventile(): array
    {
        $ventile = [[
            'Name'       => '',
            'SchaltenID' => $this->ReadPropertyInteger('VentilSchaltenID'),
            'StatusID'   => $this->ReadPropertyInteger('VentilStatusID')
        ]];
        foreach ($this->Liste('WeitereVentile') as $ventil) {
            $ventile[] = [
                'Name'       => (string) ($ventil['Name'] ?? ''),
                'SchaltenID' => (int) ($ventil['SchaltenID'] ?? 0),
                'StatusID'   => (int) ($ventil['StatusID'] ?? 0)
            ];
        }
        return $ventile;
    }

    /**
     * Ventile, deren Status nicht dem gewünschten Stand entspricht.
     */
    private function VentileAbweichend(bool $offen): array
    {
        return array_values(array_filter($this->Ventile(), function ($ventil) use ($offen) {
            return (IPS_VariableExists($ventil['StatusID']) && GetValueBoolean($ventil['StatusID'])) != $offen;
        }));
    }

    /**
     * Mindestens ein Ventil ist offen. So läuft die Pumpe, bis alle zu sind.
     */
    private function VentilOffen(): bool
    {
        return count($this->VentileAbweichend(false)) > 0;
    }

    private function Grund(string $text): void
    {
        $this->SetValue('Grund', $text);
    }

    private function Vorgabe(string $ident, $wert): void
    {
        $id = $this->GetIDForIdent($ident);
        if (IPS_GetVariable($id)['VariableUpdated'] == 0) {
            $this->SetValue($ident, $wert);
        }
    }

    private function TimerStoppen(): void
    {
        $this->SetTimerInterval('Fuehler', 0);
        $this->SetTimerInterval('Fenster', 0);
    }

    private function Begrenzen(float $wert): float
    {
        $wert = min(max($wert, self::SOLL_MIN), self::SOLL_MAX);
        return round(round($wert / self::SOLL_SCHRITT) * self::SOLL_SCHRITT, 1);
    }

    private function Temperatur(float $wert): string
    {
        return number_format($wert, 1, ',', '');
    }

    private function Liste(string $name): array
    {
        return json_decode($this->ReadPropertyString($name), true) ?: [];
    }
}
