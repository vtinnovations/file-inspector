<?php

/*
 * File Inspector
 *
 * Package: vtinnovations/file-inspector
 * Copyright: V&T Innovations Team
 * Licence: LGPL-3.0-or-later
 * Website: https://www.v-t.one
 */

declare(strict_types=1);

/*
 * Beschriftungen für den Lizenzbereich unter Contao → Einstellungen.
 *
 * Die Legende teilen sich alle V&T-Pakete auf diesem Bildschirm. Die Feldbezeichnung unten,
 * als eigene Überschrift dieses Abschnitts dargestellt, unterscheidet ihn von den Geschwistern.
 */

$GLOBALS['TL_LANG']['tl_settings']['vtone_licence_legend'] = 'V-T.ONE Licence management';
$GLOBALS['TL_LANG']['tl_settings']['fi_license_panel']  = ['File Inspector', 'Die File-Inspector-Lizenz dieser Installation aktivieren, aktualisieren oder entfernen.'];

$GLOBALS['TL_LANG']['tl_settings']['fi_lic_key_stored']       = 'Schlüssel';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_package']          = 'Paket';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_pkg_free']         = 'Kostenlos';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_pkg_pro']          = 'Pro';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_pkg_demo']         = 'Demo';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_from']             = 'Gültig ab';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_expires']          = 'Gültig bis';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_verified']         = 'Zuletzt geprüft';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_key_input']        = 'Lizenzschlüssel';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_key_placeholder']  = 'XXXXX-XXXXX-XXXXX-XXXXX';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_lifetime']         = 'unbegrenzt';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_never']            = 'nie';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_no_domain']        = 'Für keine Startseite ist eine Domain konfiguriert, daher kann keine Lizenz aktiviert werden. Bitte zuerst die Domain der Startseite eintragen.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_confirm_remove']   = 'Die Lizenz von dieser Installation entfernen? File Inspector sperrt seine Funktionen, bis eine neue Lizenz aktiviert wird.';

$GLOBALS['TL_LANG']['tl_settings']['fi_lic_btn_activate'] = 'Verify and Activate Licence';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_btn_refresh']  = 'Update Licence';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_btn_remove']   = 'Remove Licence';

$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_paid']       = 'Pro-Lizenz aktiv';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_free']       = 'Kostenlose Lizenz aktiv';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_expired_fallback'] = 'Pro-Lizenz abgelaufen — kostenlose Funktionen aktiv';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_none']       = 'Keine aktive Lizenz';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_refresh']    = 'Aktualisierung erforderlich — „Update Licence“ wählen';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_expired']    = 'Lizenz abgelaufen';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_domain']     = 'Die Lizenz ist an keine hier konfigurierte Domain gebunden';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_no_domain']  = 'Für diese Installation ist keine Domain konfiguriert';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_no_anchors'] = 'Dieser Build kann Lizenzen nicht prüfen';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_withdrawn'] = 'Lizenz für diese Installation entzogen';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_lease']     = 'Lizenz muss erneut geprüft werden — „Lizenz aktualisieren“ wählen';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_moved_to']        = 'Jetzt freigegeben für';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_state_invalid']    = 'Keine gültige Lizenz';

$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_paid']         = 'Pro-Lizenz aktiv. Alle Funktionen sind freigeschaltet.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_free']         = 'Kostenlose Lizenz aktiv. Für den vollen Funktionsumfang auf Pro upgraden.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_no_key']       = 'Bitte den Lizenzschlüssel eingeben, um dieses Paket zu aktivieren.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_no_domain']    = 'Für diese Installation ist keine Domain konfiguriert. Bitte die Domain in der Startseite hinterlegen und erneut versuchen.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_no_anchors']   = 'Dieser Build kann Lizenzen nicht prüfen. Bitte das Paket aus einem offiziellen Release neu installieren.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_unavailable']  = 'Der Lizenzdienst war nicht erreichbar. Die installierte Lizenz bleibt aktiv.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_rejected']     = 'Das Lizenzpaket konnte für diese Installation nicht verifiziert werden und wurde verworfen. Die installierte Lizenz bleibt unverändert.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_store_failed'] = 'Die Lizenz wurde verifiziert, konnte aber nicht gespeichert werden. Bitte prüfen, ob var/file_inspector/ beschreibbar ist.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_removed']      = 'Lizenz von dieser Installation entfernt.';
$GLOBALS['TL_LANG']['tl_settings']['fi_lic_msg_denied']       = 'Dieser Lizenzschlüssel wurde abgelehnt. Bitte Schlüssel und gebundene Domains unter v-t.one prüfen.';
