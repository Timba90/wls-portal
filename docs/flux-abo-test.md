# WLS Flux: Abo-Test und reguläre Läufe

## Test im Portal

1. **Flux-Abo-Vorschau** öffnen, einen internen Testkunden und Monat oder Jahr wählen. Beim Jahrestakt den gewünschten ersten regulären Termin eintragen.
2. Sammelposition anlegen, freien Rechnungstitel und Preisart wählen. Zwei Domains oder Leistungen zuordnen. Optional eine zweite Position mit sichtbarer Aufschlüsselung anlegen.
3. Unter **Flux-Anbindung und Testlauf** prüfen, ob die Rechnungsadresse des internen, mit Flux abgeglichenen Testkunden angezeigt wird. Abo-Typ und passenden Verkaufssteuersatz übernehmen. Ohne reguläre Läufe ist der Folgeauftragstyp optional.
4. **Flux-Testentwurf anlegen** und bestätigen. In Flux die zurückgemeldete Nummer und den Titel `WLS TEST` suchen. Position, Nettobetrag und optional sichtbare Einzelheiten mit der Portal-Vorschau vergleichen. Der Entwurf hat **keinen Zeitplan**.
5. Derselbe Test mit unverändertem Stand ergibt dieselbe Nummer. Nach Entfernen eines Mitglieds bleibt das Mitglied im Portalverlauf; ein neuer Testentwurf enthält es nicht mehr. Die Aufschlüsselung alter Übertragungen ändert sich nicht.

Der Portal-Test erstellt einen echten, nicht terminierten Flux-Entwurf. Keine Rechnungsstellung, Druckfunktion oder E-Mail auslösen. Keine reale Kundenadresse zu Testzwecken verwenden.

## Reguläre Läufe (getrennt vom Testbetrieb)

- Erst nach dem Test `FLUX_ALLOW_BILLING_RUNS=true` am Portal setzen, Konfiguration neu laden und den gewünschten einzelnen Plan für die Automatik speichern. Plan, Kunde und Abo-/Folgeauftragstyp vor Freigabe prüfen.
- Der Abgleich läuft täglich um 06:00 Uhr (Berlin) nach den Importen. Bei Monatsende oder am Jahrestermin entsteht pro Kundenplan und Datum eine eigene, dauerhaft nachvollziehbare Flux-Vorlage. Neue und beendete Zuordnungen gelten ab ihrem nächsten regulären Lauf, nicht rückwirkend. Das Portal ändert keine historische Flux-Vorlage oder Folgerechnung.
- Die Flux-Vorlage wird zuerst ohne aktiven Zeitplan angelegt, dann vollständig zurückgelesen. Erst danach wird der auf dieses Datum begrenzte Zeitplan für 10:00 Uhr aktiviert. Der Eintrag „Termin bestätigt“ bedeutet nicht, dass die Rechnung erzeugt oder versendet wurde.
- Voraussetzung: Lexoffice wurde am selben Tag erfolgreich gelesen. Eine aktive oder am Abrechnungstag bereits ausgeführte Lexoffice-Serie für den Kunden verhindert die automatische Terminierung. Eindeutige Überschneidungen bei Mitgliedern sperren auch Testentwürfe. Lexoffice wird nie beschrieben.
- Eine automatische Domain-Regel greift nur bei einer ausdrücklich ausgewählten Kundenleistung und einem definierten Preis. Sie akzeptiert keine Domains ohne passendes Kunden- und Leistungsmerkmal und reaktiviert keine entfernte Domain. Abweichungen sind manuell zuzuordnen. Regeln können vor dem Test im Portal sofort angewendet werden.
- Kundenversand separat freigeben: `FLUX_ALLOW_BILLING_EMAIL=true`, eine passende E-Mail-Vorlage und das Rechnungslayout am gewählten Flux-Folgeauftragstyp prüfen und Versand nur am jeweiligen Plan aktivieren. Vor Freigabe den kompletten Ablauf in Flux mit einer internen Zieladresse prüfen. Änderungen an Flags im Portal stoppen keinen bereits in Flux aktivierten Zeitplan. Bei einer Absage den Termin direkt in Flux deaktivieren.
- Nach Unterbrechungen den Auftrag anhand seiner Nummer und seinen Zeitplan in Flux prüfen. Kein manuelles zweites Abo für denselben Lauf anlegen. Ein erfolgreich angelegter Zeitplan wird nicht erneut aktiviert. Nach 09:30 startet das Portal am selben Tag keine neue Terminierung; ein versäumter Lauf wird nicht stillschweigend nachgeholt.
