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

$L = &$GLOBALS['TL_LANG']['FI'];

// ─── Common ──────────────────────────────────────────────────────────────────
$L['file']                      = 'Datei';
$L['files']                     = 'Dateien';
$L['btn_cancel']                = '✕ Abbrechen';

// ─── Main module — navigation bar ─────────────────────────────────────────
$L['nav_rerun']                 = '↺ %s wiederholen';
$L['nav_new_scan']              = '＋ Neuer Scan';
$L['nav_module']                = '🔍 File Inspector';
$L['nav_history']               = '🕐 Verlauf';
$L['nav_bin']                   = '🗑 Papierkorb';
$L['page_title']                = 'File Inspector';

// ─── Landing page ────────────────────────────────────────────────────────────
$L['landing_title']             = 'File Inspector';
$L['landing_desc']              = 'Durchsucht das Upload-Verzeichnis und vergleicht jede Datei mit allen Referenzen aus Datenbank, Inhaltsfeldern und Quellcode. Wählen Sie einen Scan-Modus, um zu beginnen.';
$L['mode_pill_fast']            = 'Empfohlen';
$L['mode_pill_slow']            = 'Gründlich';
$L['mode_pill_pro']             = '🔒 Pro';
$L['mode_normal_label']           = 'Normaler Scan';
$L['mode_deep_label']             = 'Deep Scan';
$L['mode_normal_desc']            = 'Prüft Dateifelder, Seiteninhalte, Templates, Ihren eigenen Code, Stylesheets und alle übrigen Datenbankfelder, die eine Datei nennen. Schnell und sicher auch für große Websites.';
$L['mode_deep_desc']              = 'Durchsucht zusätzlich PHP-, Twig-, JS-, CSS- und weitere Quelldateien, auch nach dynamischen Referenzen. Langsamer, findet aber mehr.';
$L['btn_start_scan']            = '▶ Scan starten';
$L['sync_scanning']             = 'Dateien werden gescannt…';

// ─── Landing dashboard (most recent scan recap) ──────────────────────────────
$L['dash_title']                = 'Auf einen Blick';
$L['dash_total_scans']          = 'Scans insgesamt';
$L['dash_referenced']           = 'Referenziert';
$L['dash_uncertain']            = 'Unsicher';
$L['dash_no_refs']              = 'Keine Referenzen gefunden';
$L['dash_savings']              = 'Mögliche Einsparung';
$L['dash_last_scan']            = 'Letzter Scan';
$L['dash_view_last']            = 'Letzten Scan ansehen';
$L['empty_no_files_title']      = 'Keine Dateien gefunden';

// ─── Limitations panel (landing page) ────────────────────────────────────────
$L['info_title']                = 'So funktioniert der Scanner &amp; seine Einschränkungen';
$L['info_intro']                = 'Der File Inspector verwendet <strong>statische Analyse</strong> — er liest Ihre Datenbank, Quellcode-Dateien und CSS-Imports, um eine Referenzkarte zu erstellen. Da die Anwendung nicht ausgeführt wird, sind einige Referenzmuster statisch nicht erkennbar.';
$L['info_status_referenced']    = 'Referenziert';
$L['info_status_referenced_desc'] = 'Mindestens eine bestätigte Referenz wurde gefunden: ein DCA-Dateiauswahl-Feld, ein Insert-Tag, ein HTML-Attribut, ein CSS-<code>url()</code> oder <code>@import</code> oder ein wörtlicher Pfad in einer Quelldatei. Diese Dateien sollten <strong>nicht</strong> gelöscht werden.';
$L['info_status_uncertain']     = 'Unsicher';
$L['info_status_uncertain_desc'] = 'Es wurde keine bestätigte Referenz gefunden, aber es gibt Hinweise, dass die Datei noch verwendet wird — zum Beispiel erscheint ihr Name im Quellcode in einem <strong>dynamischen oder mehrdeutigen</strong> Kontext, oder es handelt sich um ein Stylesheet (bzw. eine davon geladene Schrift oder Grafik), das auf eine für den Scanner unsichtbare Weise eingebunden sein könnte. Unter <em>Details</em> steht der genaue Grund; bitte manuell prüfen, bevor Sie handeln.';
$L['info_status_no_refs']       = 'Keine Referenzen gefunden';
$L['info_status_no_refs_desc']  = 'Es wurde keinerlei Referenz erkannt. Diese Dateien sind die primären Löschkandidaten — dennoch wird eine abschließende manuelle Prüfung vor dem Entfernen empfohlen.';
$L['info_cannot_detect']        = '<strong>Der Scanner kann nicht erkennen:</strong>';
$L['info_item_1']               = 'Pfade, die zur Laufzeit aus Variablen oder Konfigurationswerten zusammengesetzt werden';
$L['info_item_2']               = 'Dateien, die nur von externen Systemen referenziert werden (CDN, E-Mail-Kampagnen, Drittanbieter-Apps)';
$L['info_item_3']               = 'UUIDs in benutzerdefinierten Tabellen ohne DCA-<code>fileTree</code>-Felddefinition';
$L['info_item_4']               = 'Dateien in Contao-Extensions mit nicht-standardisierter Referenzspeicherung';
$L['info_export_hint']          = 'Erstellen Sie im Zweifelsfall ein ZIP-Export, bevor Sie Dateien löschen.';

// ─── Error / empty states ─────────────────────────────────────────────────
$L['error_scan_failed']         = 'Der Scan konnte nicht abgeschlossen werden.';
$L['msg_no_files']              = 'Im Upload-Verzeichnis wurden keine Dateien gefunden.';

// ─── Historical results banner ────────────────────────────────────────────
$L['historical_scan']           = 'Historischer Scan';
$L['historical_from']           = 'vom';
$L['historical_completed_in']   = 'abgeschlossen in';
$L['historical_run_fresh']      = 'Neuen Scan ausführen ↗';

// ─── Stat cards (results page) ────────────────────────────────────────────
$L['stat_files_scanned']        = 'Gescannte Dateien';
$L['stat_referenced']           = 'Referenziert';
$L['stat_uncertain']            = 'Unsicher';
$L['stat_no_refs']              = 'Keine Referenzen';
$L['stat_potential_savings']    = 'Einsparpotenzial';
$L['stat_skipped_sources']      = 'Übersprungene Quelldateien';
$L['stat_skipped_hint']         = 'Größenlimit für Deep Scan überschritten';

// ─── Toolbar ─────────────────────────────────────────────────────────────────
$L['btn_select_all']            = 'Alle';
$L['btn_select_none']           = 'Keine';
$L['btn_select_unreferenced']   = 'Unreferenziert';
$L['btn_select_uncertain']      = '+ Unsicher';
$L['toolbar_nothing_selected']  = 'Nichts ausgewählt';
$L['btn_zip_export']            = '📦 ZIP-Export';
$L['btn_export_delete']         = '📦🗑 Export &amp; Löschen';
$L['btn_delete_ellipsis']       = '🗑 Löschen';

// ─── Uncertain warning box ────────────────────────────────────────────────
$L['warning_uncertain_label']   = 'UNSICHER';
$L['warning_uncertain_rest']    = 'Datei(en) in Ihrer Auswahl. Diese werden möglicherweise noch auf eine Weise verwendet, die der Scanner nicht bestätigen kann — das Löschen kann Ihre Website beschädigen.';

// ─── Table headers ────────────────────────────────────────────────────────
$L['th_toggle_all']             = 'Alle umschalten';
$L['th_path']                   = 'Dateipfad';
$L['th_size']                   = 'Größe';
$L['th_modified']               = 'Geändert';
$L['th_status']                 = 'Status';

// ─── Ergebnisbereich & Berichtskopf ────────────────────────────────────────
$L['results_section_title']     = 'Ergebnisse';
$L['results_section_of']        = 'Dateien';
$L['results_show_all']          = 'Alle %s Dateien anzeigen (%s weitere)';
$L['cb_select_file']            = '%s auswählen';
$L['docket_eyebrow']            = 'File Inspector — Scan-Bericht';
$L['docket_scan_label']         = 'Scan';

// ─── Detail toggle buttons & panels ──────────────────────────────────────
$L['btn_view_evidence']         = 'Belege anzeigen (%d)';
$L['evidence_cap_total']        = '⋯ %d Referenzen insgesamt — erste %d werden angezeigt';
$L['evidence_capped']           = '⋯ Belege auf %d Einträge begrenzt';
$L['btn_why_uncertain']         = 'Warum unsicher?';
$L['detail_why_uncertain_hdr']  = 'Warum unsicher?';
$L['btn_why']                   = 'Warum?';
$L['why_no_refs_deep']          = '<strong>Keine Referenzen gefunden</strong> — Contao-Datenbanktabellen, PHP/Twig-Templates, Quelldateien und CSS-Imports wurden durchsucht. Diese Datei ist wahrscheinlich ungenutzt — prüfen Sie, ob sie nicht von einer Drittanbieter-Extension geladen wird.';
$L['why_no_refs_normal']        = '<strong>Keine Datenbankreferenzen gefunden</strong> in Contao-Tabellen oder -Feldern. Führen Sie einen <strong>Deep Scan</strong> durch, um auch PHP/Twig-Templates, Quelldateien und CSS-Imports zu prüfen.';
$L['rsn_files_share_name']      = '%d Dateien teilen diesen Namen';
$L['rsn_capped']                = '⋯ auf %d Gründe begrenzt';

// ─── Results legend ───────────────────────────────────────────────────────
$L['legend_referenced']         = 'Bestätigte Referenz gefunden — nicht löschen.';
$L['legend_uncertain']          = 'Möglicherweise in Verwendung, aber nicht bestätigt — siehe Details, vor dem Löschen prüfen.';
$L['legend_no_refs']            = 'Keine Referenz erkannt — Löschkandidat.';

// ─── About / limitations panel (results page) ────────────────────────────
$L['about_title']               = 'Über diesen Scanner &amp; bekannte Einschränkungen';
$L['about_intro']               = 'Ergebnisse werden durch <strong>statische Analyse</strong> erzeugt — der Scanner liest Datenbank, Quelldateien und CSS-Imports, ohne die Anwendung auszuführen. Einige Referenzmuster können so nicht erkannt werden. <strong>Prüfen Sie Kandidaten stets manuell und erstellen Sie vor dem Löschen ein ZIP-Export.</strong>';
$L['about_warning']             = 'Das Label „Keine Referenzen gefunden" bedeutet NICHT, dass eine Datei definitiv ungenutzt ist.';
$L['about_cannot_detect']       = 'Der Scanner kann nicht erkennen:';
$L['about_item_1']              = 'Pfade, die zur Laufzeit aus Variablen oder Konfigurationswerten zusammengesetzt werden (dynamische Konstruktion)';
$L['about_item_2']              = 'Dateien, die nur von externen Systemen referenziert werden — CDN, E-Mail-Kampagnen, Drittanbieter-Integrationen';
$L['about_item_3']              = 'UUIDs in benutzerdefinierten Tabellen ohne DCA-<code>fileTree</code>-Felddefinition';
$L['about_item_4']              = 'Contao-Extensions mit nicht-standardisierter oder undokumentierter Referenzspeicherung';
$L['about_item_5']              = 'Dateien, die nach dem Scan-Zeitpunkt in das Upload-Verzeichnis hinzugefügt wurden';
$L['about_deep_scan_note']      = 'Verwenden Sie den <strong>Deep Scan</strong>, um auch PHP-, Twig-, HTML-, JavaScript/TypeScript-, CSS/SCSS/LESS- und JSON/YAML/XML/SVG-Quelldateien auf Teilpfad- und Dateinamenreferenzen zu prüfen. Unsichere Ergebnisse aus dem Deep Scan weisen auf Dateien hin, die besondere Aufmerksamkeit erfordern.';

// ─── JS strings (output via json_encode into inline <script>) ────────────
$L['js_start_normal']           = '▶ Normalen Scan starten';
$L['js_start_deep']             = '▶ Deep Scan starten';
$L['js_nothing_selected']       = 'Nichts ausgewählt';

// ─── Export & Delete page ─────────────────────────────────────────────────
$L['ed_page_title']             = 'Export &amp; Löschen';
$L['ed_iframe_title']           = 'Export-Download';
$L['ed_success_title']          = 'Export erfolgreich erstellt.';
$L['ed_success_msg']            = 'Ein ZIP-Archiv der ausgewählten Dateien wurde auf Ihren Computer heruntergeladen. Es wurden noch keine Dateien gelöscht.';
$L['ed_stat_files']             = 'Ausgewählte Dateien';
$L['ed_stat_size']              = 'Gesamtgröße';
$L['ed_download_auto']          = 'Ihr Download sollte automatisch starten. Falls nicht,';
$L['ed_download_link']          = 'hier klicken, um den Export herunterzuladen';
$L['ed_warning_note']           = '⚠ Durch Klicken auf <strong>In den Papierkorb verschieben</strong> werden die %d %s oben aus dem Dateisystem und dem Dateimanager entfernt und in den Papierkorb verschoben. Sie können sie jederzeit aus dem Papierkorb wiederherstellen und behalten zusätzlich den heruntergeladenen Export als Sicherung.';
$L['btn_delete_files_now']      = '🗑 In den Papierkorb verschieben';
$L['js_confirm_ed']             = '%d %s in den Papierkorb verschieben?';

// ─── Scan History page ────────────────────────────────────────────────────
$L['history_page_title']        = 'Scan-Verlauf';
$L['history_n_scans']           = '%d Scan gespeichert';
$L['history_n_scans_pl']        = '%d Scans gespeichert';
$L['history_btn_new_scan']      = '▶ Neuer Scan';

// ─── History — sort / filter / search controls ───────────────────────────────
$L['hist_search_ph']            = 'Scans durchsuchen…';
$L['hist_filter_label']         = 'Modus';
$L['hist_filter_all']           = 'Alle';
$L['hist_filter_normal']        = 'Normal';
$L['hist_filter_deep']          = 'Tief';
$L['hist_sort_label']           = 'Sortieren';
$L['hist_sort_newest']          = 'Neueste zuerst';
$L['hist_sort_oldest']          = 'Älteste zuerst';
$L['hist_sort_duration']        = 'Längste Dauer';
$L['hist_sort_unref']           = 'Meiste ohne Referenz';
$L['hist_no_matches']           = 'Keine Scans entsprechen den Filtern';
$L['history_empty_title']       = 'Noch keine Scans gespeichert';
$L['history_empty_msg']         = 'Führen Sie Ihren ersten Scan durch und die Ergebnisse erscheinen hier automatisch. Jeder Scan wird gespeichert, damit Sie Ergebnisse im Laufe der Zeit vergleichen können.';
$L['history_btn_start_first']   = '▶ Ersten Scan starten';
$L['history_lbl_files']         = 'Dateien';
$L['history_lbl_referenced']    = 'referenziert';
$L['history_lbl_uncertain']     = 'unsicher';
$L['history_lbl_unreferenced']  = 'unreferenziert';
$L['history_btn_details']       = '↗ Details';
$L['history_file_missing']      = 'Ergebnisdatei fehlt';
$L['history_delete']            = '🗑 Löschen';
$L['history_delete_confirm']    = 'Scan #%d endgültig löschen? Dies kann nicht rückgängig gemacht werden.';

// ─── Verlauf: automatisches Löschen (Aufbewahrung) ────────────────────────────
$L['ret_enable']                = 'Scans automatisch löschen, die älter sind als';
$L['ret_days']                  = 'Tage';
$L['ret_days_label']            = 'Anzahl der Tage, für die Scans aufbewahrt werden';
$L['ret_save']                  = '💾 Speichern';
$L['ret_hint']                  = 'Wird nach jedem Scan und durch den täglichen Cron angewendet. Der neueste Scan bleibt immer erhalten.';

// ─── Flash-Meldungen (Backend-Benachrichtigungen) ─────────────────────────────
$L['msg_invalid_token']             = 'Ungültiges oder abgelaufenes Anfrage-Token. Bitte laden Sie die Seite neu und versuchen Sie es erneut.';
$L['msg_scan_invalid_id']           = 'Ungültige Scan-ID. Es wurde nichts gelöscht.';
$L['msg_scan_deleted']              = 'Scan #%d gelöscht.';
$L['msg_scan_delete_failed']        = 'Scan konnte nicht gelöscht werden: %s';
$L['msg_retention_saved']           = 'Einstellungen zur Verlaufsaufbewahrung gespeichert.';
$L['msg_retention_failed']          = 'Aufbewahrungseinstellungen konnten nicht gespeichert werden: %s';
$L['msg_scan_not_found']            = 'Scan-Datensatz #%d nicht gefunden.';
$L['msg_scan_not_found_results']    = 'Scan-Datensatz #%d nicht gefunden oder die Ergebnisdatei fehlt.';
$L['msg_no_valid_files']            = 'Keine gültigen Dateien in der Auswahl gefunden. Die Dateien wurden möglicherweise bereits gelöscht.';
$L['msg_no_valid_files_alt']        = 'Keine gültigen Dateien in der Auswahl gefunden. Sie wurden möglicherweise bereits gelöscht.';
$L['msg_zip_failed']                = 'ZIP-Export konnte nicht erstellt werden: %s';
$L['msg_no_files_selected']         = 'Keine Dateien ausgewählt. Bitte wählen Sie mindestens eine Datei aus, bevor Sie fortfahren.';
$L['msg_too_many_files']            = 'Zu viele Dateien ausgewählt (%d). Die maximale Stapelgröße beträgt %d. Bitte teilen Sie die Auswahl in kleinere Stapel auf.';
$L['msg_no_files_deletion']         = 'Keine Dateien in der Löschanfrage gefunden. Es wurde nichts gelöscht.';
$L['msg_no_valid_remained']         = 'Es sind keine gültigen Dateien in der Auswahl verblieben. Es wurde nichts gelöscht (Dateien wurden möglicherweise bereits entfernt).';
$L['msg_some_excluded']             = '%d ausgewählte(s) Element(e) wurden übersprungen (über dem Stapellimit von %d Dateien, außerhalb des Upload-Verzeichnisses oder bereits entfernt).';
$L['msg_files_deleted']             = '%d Datei(en) (%s) in den Papierkorb verschoben.';
$L['msg_files_deleted_export']      = '%d Datei(en) (%s) in den Papierkorb verschoben. Vor dem Löschen wurde ein ZIP-Export heruntergeladen.';
$L['msg_files_delete_failed']       = '%d Datei(en) konnten nicht gelöscht werden. Details finden Sie im Löschprotokoll unter var/log/file_inspector/deletions.log.';
$L['msg_in_use_kept']               = '%d ausgewählte Datei(en) wurden nicht gelöscht, weil sie inzwischen verwendet werden: %s. Führen Sie einen neuen Scan aus, um den aktuellen Stand zu sehen.';
$L['msg_in_use_more']               = '… und %d weitere';
$L['msg_minify_no_selection']       = 'Keine Dateien ausgewählt. Es wurde nichts minifiziert.';
$L['msg_minify_no_valid']           = 'Es sind keine gültigen CSS-/JS-Dateien in der Auswahl verblieben (sie wurden möglicherweise bereits entfernt).';
$L['msg_minify_some_excluded']      = '%d ausgewählte(s) Element(e) wurden übersprungen (keine CSS-/JS-Datei, außerhalb des Upload-Verzeichnisses, über dem Stapellimit oder bereits entfernt).';
$L['msg_minify_done']               = '%d Datei(en) minifiziert, %s eingespart.';
$L['msg_minify_skipped']            = '%d Datei(en) waren bereits minimal und wurden nicht verändert.';
$L['msg_minify_some_failed']        = '%d Datei(en) konnten nicht minifiziert werden. Details finden Sie im Protokoll unter var/log/file_inspector/minify.log.';
$L['msg_minify_broken']             = '%s wurde nicht minifiziert, weil die Datei fehlerhaft aussieht (%s). Bitte die Datei korrigieren und erneut versuchen.';
$L['msg_images_no_selection']       = 'Keine Dateien ausgewählt. Es wurde nichts konvertiert.';
$L['msg_images_no_target']          = 'Bitte wählen Sie ein Zielformat aus.';
$L['msg_images_no_valid']           = 'Es sind keine gültigen Bilddateien in der Auswahl verblieben (sie befinden sich möglicherweise bereits im Zielformat, wurden bereits entfernt oder liegen außerhalb des Upload-Verzeichnisses).';
$L['msg_images_some_excluded']      = '%d ausgewählte(s) Element(e) wurden übersprungen (kein Bild, bereits im Zielformat, außerhalb des Upload-Verzeichnisses, über dem Stapellimit oder bereits entfernt).';
$L['msg_images_done']               = '%d Datei(en) nach %s konvertiert.';
$L['msg_images_skipped_collision']  = '%d Datei(en) wurden übersprungen, da am Zielpfad bereits eine Datei vorhanden ist.';
$L['msg_images_some_failed']        = '%d Datei(en) konnten nicht konvertiert werden. Details finden Sie im Protokoll unter var/log/file_inspector/image_optimization.log.';
$L['msg_export_store_failed']       = 'Das Export konnte nicht gespeichert werden: %s';
$L['msg_export_not_found']          = 'Export nicht gefunden oder abgelaufen. Bitte führen Sie „Export & Löschen“ erneut aus.';
$L['msg_export_session_expired']    = 'Die Export-Sitzung ist abgelaufen oder konnte nicht gefunden werden. Es wurden keine Dateien gelöscht. Bitte führen Sie „Export & Löschen“ erneut aus.';
$L['msg_export_cancelled']          = '„Export & Löschen“ abgebrochen. Es wurden keine Dateien gelöscht.';
$L['msg_usage_file_not_found']      = 'Diese Datei wurde im letzten Scan nicht gefunden.';
$L['msg_ignore_saved']              = 'Ignorierregeln erfolgreich gespeichert.';
$L['msg_settings_save_failed']      = 'Einstellungen konnten nicht gespeichert werden: %s';
$L['msg_settings_reset']            = 'Einstellungen auf Standardwerte zurückgesetzt.';
$L['msg_settings_reset_failed']     = 'Einstellungen konnten nicht zurückgesetzt werden: %s';
$L['msg_generic_error_detail']      = 'bitte versuchen Sie es erneut oder prüfen Sie die Server-Logs';
$L['msg_scan_tick_failed']          = 'Der Scan ist unerwartet fehlgeschlagen; bitte versuchen Sie es erneut.';

// ─── Validierungsfehler für Ignorierregeln ────────────────────────────────────
$L['val_path_traversal']            = 'Pfad-Traversierung nicht erlaubt';
$L['val_folder_too_long']           = 'Zu lang (max. %d Zeichen)';
$L['val_ext_empty']                 = 'Erweiterung darf nicht leer sein';
$L['val_ext_too_long']              = 'Zu lang (max. %d Zeichen)';
$L['val_folder_empty']              = 'Ordner darf nicht leer sein';
$L['val_control_char']              = 'Ungültiges Zeichen (Steuerzeichen)';
$L['val_ext_chars']                 = 'Ungültige Zeichen — erlaubt: Buchstaben, Ziffern, -, _, *, ?, [ ] und Punkte zwischen Teilen (z. B. tar.gz)';

// ─── Scan Detail page ─────────────────────────────────────────────────────
$L['detail_title']              = 'Scan #%d';
$L['detail_started']            = '📅 Gestartet: %s';
$L['detail_finished']           = '🏁 Beendet: %s';
$L['detail_duration_label']     = '⏱ Dauer: %s s';
$L['detail_btn_view_results']   = '↗ Ergebnisse anzeigen';
$L['detail_btn_results_na']     = 'Ergebnisse nicht verfügbar';
$L['detail_results_na_tooltip'] = 'Ergebnisdatei nicht auf dem Server gefunden';

$L['detail_stat_total']         = 'Dateien gesamt';
$L['detail_stat_total_sub']     = 'gescannt im Upload-Verzeichnis';
$L['detail_stat_referenced']    = 'Referenziert';
$L['detail_stat_referenced_sub'] = 'bestätigte Referenzen gefunden';
$L['detail_stat_uncertain']     = 'Unsicher';
$L['detail_stat_uncertain_sub'] = 'mögliche Referenzen — erst prüfen';
$L['detail_stat_no_refs']       = 'Keine Referenzen gefunden';
$L['detail_stat_no_refs_sub']   = 'Kandidaten zur Prüfung';
$L['detail_stat_savings']       = 'Einsparpotenzial';
$L['detail_stat_savings_sub']   = 'bei Löschung aller Kandidaten';
$L['detail_stat_skipped']       = 'Übersprungene Quellen';
$L['detail_stat_skipped_sub']   = '%s über Größenlimit';
$L['detail_stat_duration']      = 'Dauer';
$L['detail_stat_dur_normal']    = 'Normaler Scan';
$L['detail_stat_dur_deep']      = 'Deep Scan';

$L['detail_savings_title']      = '%s Einsparpotenzial beim Speicherplatz';
$L['detail_savings_desc']       = '%d %s ohne Referenzen gefunden. Bitte die vollständigen Ergebnisse prüfen, bevor Dateien gelöscht werden — statische Analyse kann nicht jede Referenzart erkennen.';
$L['detail_btn_view_select']    = 'Dateien anzeigen &amp; auswählen';

$L['detail_panel_scan']         = 'Scan-Details';
$L['detail_kv_scan_id']         = 'Scan-ID';
$L['detail_kv_mode']            = 'Modus';
$L['detail_kv_status']          = 'Status';
$L['detail_kv_operator']        = 'Benutzer';
$L['detail_operator_system']    = 'System';
$L['detail_kv_results_file']    = 'Ergebnisdatei';
$L['detail_results_present']    = '✓ Vorhanden';
$L['detail_results_missing']    = '✗ Fehlt';

$L['detail_panel_timing']       = 'Zeitangaben';
$L['detail_kv_started']         = 'Gestartet um';
$L['detail_kv_finished']        = 'Beendet um';
$L['detail_kv_duration']        = 'Dauer';
$L['detail_kv_total_files']     = 'Dateien gesamt';
$L['detail_kv_skipped']         = 'Übersprungene Quellen';

$L['detail_panel_config']       = 'Scan-Konfiguration zum Zeitpunkt der Ausführung';
$L['detail_cfg_mode']           = 'Scan-Modus';
$L['detail_cfg_folders']        = 'Ignorierte Ordner-Suffixe';
$L['detail_cfg_extensions']     = 'Ignorierte Dateierweiterungen';
$L['detail_cfg_none']           = 'keine';
$L['detail_cfg_max_size']       = 'Maximale Quelldateigröße';
$L['detail_cfg_max_size_hint']  = 'Quelldateien über diesem Limit werden übersprungen';
$L['detail_cfg_recorded_at']    = 'Konfiguration aufgezeichnet am';

$L['detail_no_config']          = 'ℹ Kein Konfigurations-Snapshot für diesen Scan verfügbar — er wurde vor der Einführung der Metadaten-Funktion gespeichert.';
$L['detail_active_rules_title']     = 'Aktuell aktive Ignorierregeln';
$L['detail_active_rules_configure'] = 'Konfigurieren';
$L['detail_active_rules_changed']   = 'geändert';
$L['detail_active_rules_diff']      = 'Die aktiven Ignorierregeln weichen von der für diesen Scan verwendeten Konfiguration ab. Ein neuer Scan würde andere Regeln verwenden und möglicherweise andere Ergebnisse liefern.';
$L['detail_btn_view_full']      = '↗ Vollständige Ergebnisse anzeigen';
$L['detail_results_deleted']    = '✗ Die vollständige Ergebnisdatei für diesen Scan ist nicht mehr auf dem Server vorhanden. Sie wurde möglicherweise durch die Aufbewahrungsrichtlinie oder manuell gelöscht.';

// ─── Evidence-Viewer-Modal ───────────────────────────────────────────────────
$L['ev_btn_details']          = 'Details';
$L['ev_modal_title']          = 'Datei-Nachweis';
$L['ev_close']                = 'Schließen';
$L['ev_file_status']          = 'Status';
$L['ev_file_size']            = 'Größe';
$L['ev_file_modified']        = 'Zuletzt geändert';
$L['ev_uuid']                 = 'DBAFS-UUID';
$L['ev_section_evidence']     = 'Gefundene Referenzen';
$L['ev_section_uncertainty']  = 'Unsicherheitsindikatoren';
$L['ev_section_no_refs']      = 'Analyseergebnis';
$L['ev_total_hint']           = '%d von %d Referenzen angezeigt (begrenzt)';
$L['ev_rsn_candidates']       = '%d Dateien teilen diesen Dateinamen';
$L['ev_no_refs_body']         = 'Bei diesem Scan wurden keinerlei Referenzen gefunden. Diese Datei ist ein Löschkandidat — prüfen Sie, ob sie nicht dynamisch oder von einem externen System geladen wird.';
$L['ev_loading']              = 'Nachweise werden geladen…';
$L['ev_error']                = 'Nachweisdaten konnten nicht geladen werden. Bitte erneut versuchen.';
$L['ev_confidence_high']      = 'Hohe Sicherheit — bestätigte Referenz gefunden';
$L['ev_confidence_uncertain'] = 'Unsicher — vor dem Löschen sorgfältig prüfen';
$L['ev_confidence_none']      = 'Keine Referenzen gefunden — Löschkandidat';

// Datei-Nachweis — Referenzen in verständlicher Sprache
$L['ev_kind_dca_file_field']  = 'In einem Dateiauswahlfeld ausgewählt';
$L['ev_kind_insert_tag']      = 'Über ein Datei-Insert-Tag eingebunden';
$L['ev_kind_html_attribute']  = 'Im Seiteninhalt verlinkt oder eingebettet';
$L['ev_kind_css_url']         = 'Aus einem Stylesheet referenziert';
$L['ev_kind_css_import']      = 'Von einem Stylesheet importiert';
$L['ev_kind_bare_path']       = 'Über den Dateipfad erwähnt';
$L['ev_kind_db_path']         = 'Als Dateipfad in einem Datenbankfeld gespeichert';
$L['ev_kind_db_uuid']         = 'Über die UUID in einem Datenbankfeld gespeichert';
$L['ev_kind_default']         = 'Referenz gefunden';
$L['ev_kind_in_source']       = '%s (in einer Template-/Quelldatei)';

// ─── Evidence Viewer — concise "Type" badges ─────────────────────────────────
$L['ev_type_database']        = 'Datenbank';
$L['ev_type_css']             = 'CSS';
$L['ev_type_php']             = 'PHP';
$L['ev_type_twig']            = 'Twig';
$L['ev_type_html']            = 'HTML';
$L['ev_type_js']              = 'JavaScript';
$L['ev_type_json']            = 'JSON';
$L['ev_type_yaml']            = 'YAML';
$L['ev_type_xml']             = 'XML';
$L['ev_type_source']          = 'Quelldatei';
$L['ev_type_webp']            = 'WebP';
$L['ev_type_avif']            = 'AVIF';
$L['ev_type_ico']             = 'ICO';
$L['ev_type_svg']             = 'SVG';
$L['ev_type_bmp']             = 'BMP';
$L['ev_type_gif']             = 'GIF';
$L['ev_type_png']             = 'PNG';
$L['ev_type_jpg']             = 'JPG';
$L['ev_type_jpeg']            = 'JPEG';

$L['ev_loc_in_file']          = 'In Datei „%s“';
$L['ev_loc_in_file_line']     = 'In Datei „%s“, Zeile %s';
$L['ev_loc_db_field']         = '%s → Feld „%s“';
$L['ev_loc_db_field_id']      = '%s → Feld „%s“ (Datensatz #%s)';
$L['ev_loc_parent_chain']     = ' · in %s';
$L['ev_loc_parent_generic']   = 'übergeordneter Datensatz #%d';

$L['ev_tech_details']         = 'Technische Details';
$L['ev_tech_source']          = 'Quelle:';
$L['ev_tech_match_type']      = 'Treffertyp:';
$L['ev_tech_value']           = 'Gefundener Wert:';

// Verständliche Namen für Datenbanktabellen im Datei-Nachweis. Eigene Tabellen
// hier ergänzen, damit Bediener eine erkennbare Bezeichnung statt des rohen
// „tl_*"-Namens sehen. Nicht gelistete Tabellen erhalten einen aufbereiteten Namen.
$L['table_names'] = [
    'tl_content'         => 'Seiteninhalt',
    'tl_article'         => 'Artikel',
    'tl_page'            => 'Seite',
    'tl_news'            => 'Nachrichtenartikel',
    'tl_news_archive'    => 'Nachrichtenarchiv',
    'tl_calendar_events' => 'Kalendertermin',
    'tl_faq'             => 'FAQ',
    'tl_module'          => 'Frontend-Modul',
    'tl_form'            => 'Formular',
    'tl_form_field'      => 'Formularfeld',
    'tl_member'          => 'Mitglied',
    'tl_user'            => 'Backend-Benutzer',
    'tl_files'           => 'Datei',
    'tl_layout'          => 'Seitenlayout',
    'tl_theme'           => 'Theme',
    'tl_style_sheet'     => 'Stylesheet',
    'tl_tc_product'      => 'Produkt',
];

// ─── Ignorierregeln-Einstellungsseite ────────────────────────────────────────
$L['nav_settings']               = '⚙ Ignorierregeln';
$L['settings_page_title']        = 'Ignorierregeln konfigurieren';
$L['settings_sub']               = 'Dateien und Ordner, die diesen Regeln entsprechen, werden bei allen Scans übersprungen. Änderungen gelten ab dem nächsten Scan-Lauf.';
$L['settings_badge_custom']      = 'angepasst';
$L['settings_badge_default']     = 'Standard';
$L['settings_badge_default_entry'] = 'Standard';
$L['settings_badge_glob']        = 'Wildcard';
$L['settings_remove_entry']      = 'Entfernen';
$L['settings_notice_php']        = '<strong>PHP-, PHAR- und PHTML-Dateien sind standardmäßig ausgeschlossen</strong>, um das versehentliche Löschen von ausführbarem Quellcode zu verhindern. Entfernen Sie sie nur, wenn Sie die Auswirkungen kennen.';
$L['settings_section_folders']   = 'Ignorierte Ordner';
$L['settings_section_extns']     = 'Ignorierte Dateiendungen';
$L['settings_active_label']      = 'Aktive Einträge';
$L['settings_empty_notice']      = 'Keine Einträge — alle Ordner werden gescannt';
$L['settings_empty_ext_notice']  = 'Keine Einträge — alle Dateitypen werden gescannt';
$L['settings_add_folder']        = 'Ordnername oder Muster hinzufügen…';
$L['settings_add_ext']           = 'Dateiendung hinzufügen (ohne Punkt)…';
$L['settings_add_btn']           = '+ Hinzufügen';
$L['settings_folders_desc']      = 'Ein Ordner pro Eintrag, Groß-/Kleinschreibung egal. Ein einfacher Name wie <code>archive</code> oder <code>alte Bilder</code> überspringt jeden Ordner dieses Namens, in jeder Tiefe (<code>files/archive/**</code>, <code>files/2024/Archive/**</code>). Ein Pfad wie <code>Bilder/Archiv</code> überspringt genau diesen Ordner unterhalb von <code>files/</code>. Platzhalter <code>*</code>, <code>?</code> und <code>[…]</code> gelten je Ordnername.';
$L['settings_extns_desc']        = 'Endungen <strong>ohne</strong> führenden Punkt eingeben (z. B. <code>php</code>, nicht <code>.php</code>); Groß-/Kleinschreibung egal. Doppelte Endungen wie <code>tar.gz</code> funktionieren, ebenso Platzhalter wie <code>ph*</code>.';
$L['settings_wildcard_hint']     = '<strong>Wildcard-Muster</strong> werden unterstützt: <code>*</code> entspricht einer beliebigen Zeichenfolge, <code>?</code> einem einzelnen Zeichen, <code>[abc]</code> einer Zeichenklasse. Reguläre Ausdrücke werden noch nicht unterstützt.';
$L['settings_wc_star']           = 'beliebige Zeichen';
$L['settings_wc_star2']          = 'enthält Wort';
$L['settings_wc_q']              = 'einzelnes Zeichen';
$L['settings_wc_range']          = 'beginnt mit Ziffer';
$L['settings_btn_save']          = '💾 Einstellungen speichern';
$L['settings_btn_reset']         = '↺ Auf Standard zurücksetzen';
$L['settings_confirm_reset']     = 'Alle Ignorierregeln auf Standard zurücksetzen? Alle benutzerdefinierten Einstellungen gehen verloren.';
$L['settings_group_scanning']   = 'Scan-Einstellungen';

// ── Datei-Verwendungs-Explorer ────────────────────────────────────────────────
$L['nav_usage']                   = '🔎 Verwendung';
$L['usage_page_title']            = 'Datei-Verwendungs-Explorer';
$L['usage_intro']                 = 'Wählen Sie eine Datei, um genau zu sehen, wo sie verwendet wird, und springen Sie direkt zum Datensatz, den Sie bearbeiten möchten. Die Ergebnisse stammen aus dem letzten Scan — es wird nichts neu gescannt.';
$L['usage_no_scan_title']         = 'Noch keine Scan-Daten';
$L['usage_no_scan_sub']           = 'Bitte führen Sie zuerst einen Scan durch. Sobald ein Scan abgeschlossen ist, können Sie hier sehen, wo jede Datei verwendet wird.';
$L['usage_run_scan_btn']          = '▶ Scan starten';
$L['usage_search_label']          = 'Nach Dateiname oder Pfad suchen';
$L['usage_search_placeholder']    = 'z. B. logo.png oder files/images/';
$L['usage_search_btn']            = '🔎 Suchen';
$L['usage_search_hint']           = 'Geben Sie einen Teil eines Dateinamens oder Pfads ein und wählen Sie dann unten eine Datei aus.';
$L['usage_results_heading']       = 'Passende Dateien';
$L['usage_results_empty']         = 'Keine Datei aus dem letzten Scan entspricht Ihrer Suche.';
$L['usage_browse_heading']        = 'Dateien im letzten Scan';
$L['usage_col_file']              = 'Datei';
$L['usage_col_size']              = 'Größe';
$L['usage_col_usage']             = 'Verwendung';
$L['usage_col_actions']           = 'Aktionen';
$L['usage_col_action']            = '';
$L['usage_btn_view']              = 'Verwendung anzeigen →';
$L['usage_used_in_one']           = 'An 1 Stelle verwendet';
$L['usage_used_in_many']          = 'An %s Stellen verwendet';
$L['usage_unused']                = 'Keine Referenzen gefunden';
$L['usage_more_files']            = 'Es werden die ersten %s Dateien angezeigt. Verfeinern Sie Ihre Suche, um die Liste einzugrenzen.';
$L['usage_section_info']          = 'Dateiinformationen';
$L['usage_section_summary']       = 'Verwendungsübersicht';
$L['usage_section_db']            = 'Datenbank-Referenzen';
$L['usage_section_templates']     = 'Template-Referenzen';
$L['usage_section_source']        = 'Quellcode-Referenzen';
$L['usage_info_path']             = 'Dateipfad';
$L['usage_info_size']             = 'Dateigröße';
$L['usage_info_modified']         = 'Geändert';
$L['usage_info_missing']          = 'Diese Datei existiert nicht mehr auf der Festplatte (Daten stammen aus dem letzten Scan).';
$L['usage_summary_total']         = 'Bekannte Verwendungen gesamt';
$L['usage_summary_db']            = 'Datenbank-Referenzen';
$L['usage_summary_templates']     = 'Template-Referenzen';
$L['usage_summary_source']        = 'Quellcode-Referenzen';
$L['usage_summary_capped']        = 'Der Scanner speichert bis zu %s Beispiele pro Datei; die Gesamtzahl kann höher sein.';
$L['usage_db_record']             = 'Datensatz';
$L['usage_db_table']              = 'Tabelle';
$L['usage_db_title']              = 'Titel';
$L['usage_db_edit']               = '✎ Bearbeiten ↗';
$L['usage_db_edit_hint']          = 'Öffnet in einem neuen Tab';
$L['usage_edit_link_label']       = 'Bearbeiten (öffnet in einem neuen Tab)';
$L['usage_db_none']               = 'Keine Datenbank-Referenzen für diese Datei.';
$L['usage_hierarchy_heading']     = 'Wo zu finden';
$L['usage_tpl_none']              = 'Keine Template-Referenzen für diese Datei.';
$L['usage_tpl_full']             = 'Vollständiger Pfad';
$L['usage_tpl_relative']          = 'Relativer Pfad';
$L['usage_tpl_line']              = 'Zeile %s';
$L['usage_copy_path']             = '⧉ Pfad kopieren';
$L['usage_copied']                = 'Kopiert!';
$L['usage_copy_prompt']           = 'Pfad kopieren:';
$L['usage_src_none']              = 'Keine Quellcode-Referenzen für diese Datei.';
$L['usage_back_to_search']        = 'Zurück zur Suche';
$L['usage_view_btn']              = '🔎 Verwendung anzeigen';

// ─── CSS/JS minifizieren ─────────────────────────────────────────────────────
$L['nav_minify']                  = '🗜 Minifizieren';
$L['minify_page_title']           = 'CSS- & JS-Dateien minifizieren';
$L['minify_intro']                = 'Jede .css- und .js-Datei in Ihrem Upload-Verzeichnis, unabhängig davon, ob sie derzeit referenziert wird. Ausgewählte Dateien werden direkt minifiziert — der ursprüngliche Inhalt wird ersetzt, es wird keine neue Datei erstellt. Das Original wird zuvor intern gesichert, sodass ein fehlerhaftes Ergebnis manuell wiederhergestellt werden kann.';
$L['minify_empty_title']          = 'Keine CSS- oder JS-Dateien gefunden';
$L['minify_empty_sub']            = 'Noch nichts zu minifizieren — laden Sie zunächst .css- oder .js-Dateien hoch.';
$L['minify_select_all']           = 'Alle auswählen';
$L['minify_select_file']          = '%s auswählen';
$L['minify_nothing_selected']     = 'Nichts ausgewählt';
$L['minify_file_singular']        = 'Datei ausgewählt';
$L['minify_files_plural']         = 'Dateien ausgewählt';
$L['minify_btn_submit']           = '🗜 Ausgewählte Dateien minifizieren';
$L['minify_badge_already']        = '✓ bereits minifiziert';
$L['minify_search_placeholder']   = 'Nach Dateiname oder Pfad suchen…';
$L['minify_folder_all']           = 'Alle Ordner';
$L['minify_no_matches']           = 'Keine Dateien entsprechen Ihrer Suche/Ihrem Filter.';

// ─── Bilder optimieren ────────────────────────────────────────────────────────
$L['nav_images']                  = '🖼 Bilder optimieren';
$L['images_page_title']           = 'Bilder optimieren';
$L['images_intro']                = 'Jede Bilddatei in Ihrem Upload-Verzeichnis. Ausgewählte Dateien werden als neue Datei im gewählten Format am selben Ort erstellt — das Original wird niemals verändert, ersetzt oder gelöscht.';
$L['images_empty_title']          = 'Keine Bilddateien gefunden';
$L['images_empty_sub']            = 'Noch nichts zu konvertieren — laden Sie zunächst Bilddateien hoch.';
$L['images_select_all']           = 'Alle auswählen';
$L['images_select_file']          = '%s auswählen';
$L['images_nothing_selected']     = 'Nichts ausgewählt';
$L['images_file_singular']        = 'Datei ausgewählt';
$L['images_files_plural']         = 'Dateien ausgewählt';
$L['images_btn_submit']           = '🖼 Ausgewählte Dateien konvertieren';
$L['images_target_label']         = 'Konvertieren nach:';
$L['images_target_webp']          = 'WebP';
$L['images_target_avif']          = 'AVIF';
$L['images_target_ico']           = 'ICO';
$L['images_dimensions']           = '%d × %d px';
$L['images_search_placeholder']   = 'Nach Dateiname oder Pfad suchen…';
$L['images_folder_all']           = 'Alle Ordner';
$L['images_no_matches']           = 'Keine Dateien entsprechen Ihrer Suche/Ihrem Filter.';
$L['images_reason_webp']          = 'Erfordert GD oder Imagick mit WebP-Unterstützung, auf diesem Server nicht verfügbar.';
$L['images_reason_avif']          = 'Erfordert GD oder Imagick mit AVIF-Unterstützung, auf diesem Server nicht verfügbar.';
$L['images_reason_svg_source']    = 'Erfordert die Imagick-Erweiterung mit SVG-Unterstützung, auf diesem Server nicht verfügbar.';
$L['images_reason_same_format']   = 'Bereits eine %s-Datei — bitte ein anderes Zielformat wählen.';
$L['images_reason_collision']     = '%s existiert bereits — zum erneuten Konvertieren zuerst löschen.';

// ── Async-Scan-Fortschrittsanzeige ────────────────────────────────────────────
$L['async_phase_collecting_refs']       = 'Referenzen einsammeln';
$L['async_phase_building_css']          = 'CSS-Abhängigkeitsgraph aufbauen';
$L['async_phase_scanning_files']        = 'Upload-Verzeichnis scannen';
$L['async_phase_analysing_uncertainty'] = 'Unsicherheiten analysieren';
$L['async_phase_finalising']            = 'Ergebnisse speichern';
$L['async_phase_complete']              = 'Abgeschlossen';
$L['async_phase_failed']                = 'Scan fehlgeschlagen';
$L['async_phase_of']                    = 'Phase %d von %d';
$L['async_items_of']                    = '%s von %s';
$L['async_files_label']                 = 'Dateien verarbeitet';
$L['async_sources_label']               = 'Quelldateien analysiert';
$L['async_btn_cancel']                  = 'Scan abbrechen';
$L['async_btn_resume']                  = 'Scan fortsetzen';
$L['async_btn_new_scan']                = 'Neuen Scan starten';
$L['async_conflict_title']              = 'Ein Scan läuft bereits';
$L['async_conflict_msg']                = 'Ein anderer Scan ist aktiv. Sie können ihn weiter verfolgen oder abbrechen und einen neuen starten.';
$L['async_error_title']                 = 'Scan-Fehler';
$L['async_error_generic']               = 'Beim Scan ist ein Fehler aufgetreten. Siehe Fehlermeldung unten.';
$L['async_completed_redirect']          = 'Scan abgeschlossen — Ergebnisse werden geladen…';

// ── Lizenzhinweise ─────────────────────────────────────────────────────────
// Die Lizenz selbst wird unter Contao → Einstellungen verwaltet; hier stehen nur die Hinweise,
// die erscheinen, wenn eine Seite oder Aktion ohne die nötige Berechtigung geöffnet wird.
$L['lic_notice_no_license']     = 'Dieses Plugin benötigt eine Lizenz. Aktivieren Sie sie unter Contao → Einstellungen → File Inspector Licence management.';
$L['lic_notice_pro_required']   = 'Diese Funktion erfordert eine Pro-Lizenz. Verwalten Sie Ihre Lizenz unter Contao → Einstellungen → File Inspector Licence management.';
$L['nav_license']               = '🔑 Lizenz';

// ─── Papierkorb ────────────────────────────────────────────────────────────
$L['bin_page_title']            = 'Papierkorb';
$L['bin_n_files']               = '%d Datei im Papierkorb';
$L['bin_n_files_pl']            = '%d Dateien im Papierkorb';
$L['bin_intro']                 = 'Gelöschte Dateien bleiben hier, bis Sie sie entfernen. Beim Wiederherstellen wird eine Datei an ihren ursprünglichen Ort zurückgelegt und ihr Datensatz im Dateimanager wiederhergestellt, sodass bestehende Verweise weiter funktionieren.';
$L['bin_empty_title']           = 'Der Papierkorb ist leer';
$L['bin_empty_msg']             = 'Mit den Aufräum-Werkzeugen gelöschte Dateien erscheinen hier und können wiederhergestellt werden.';
$L['bin_select_all']            = 'Alle auswählen';
$L['bin_select_file']           = '%s auswählen';
$L['bin_btn_restore_sel']       = '↩ Auswahl wiederherstellen';
$L['bin_btn_delete_sel']        = '🗑 Auswahl löschen';
$L['bin_btn_empty']             = '🗑 Papierkorb leeren';
$L['bin_btn_restore']           = '↩ Wiederherstellen';
$L['bin_btn_delete']            = '🗑 Löschen';
$L['bin_bytes_missing']         = 'Dateidaten fehlen';
$L['bin_status_referenced']     = 'war referenziert';
$L['bin_status_uncertain']      = 'unsicher';
$L['bin_status_unreferenced']   = 'keine Verweise';
$L['bin_status_replaced']       = 'durch Wiederherstellung ersetzt';
$L['bin_empty_confirm']         = 'ALLE Dateien im Papierkorb endgültig löschen? Dies kann nicht rückgängig gemacht werden.';
$L['bin_delete_confirm']        = 'Die ausgewählten Dateien endgültig löschen? Dies kann nicht rückgängig gemacht werden.';
$L['bin_delete_one_confirm']    = 'Diese Datei endgültig löschen? Dies kann nicht rückgängig gemacht werden.';

// ─── Konfliktlösung beim Wiederherstellen ──────────────────────────────────
$L['cf_page_title']             = 'Wiederherstellungskonflikte lösen';
$L['cf_intro']                  = '%d der ausgewählten Dateien existieren bereits an ihrem ursprünglichen Ort. Wählen Sie, ob das Vorhandene ersetzt oder die Wiederherstellung übersprungen werden soll. Nicht betroffene Dateien werden in jedem Fall wiederhergestellt. Eine ersetzte Datei wird in den Papierkorb verschoben und kann von dort wiederhergestellt werden.';
$L['cf_apply_all']              = 'Auf alle anwenden:';
$L['cf_replace_all']            = 'Alle ersetzen';
$L['cf_skip_all']               = 'Alle überspringen';
$L['cf_replace']                = '♻ Vorhandene ersetzen';
$L['cf_skip']                   = '⏭ Überspringen';
$L['cf_btn_restore']            = '↩ Wiederherstellen';

// ─── Papierkorb-Meldungen ──────────────────────────────────────────────────
$L['msg_bin_no_selection']      = 'Keine Dateien ausgewählt.';
$L['msg_restore_done']          = '%d Datei(en) wiederhergestellt.';
$L['msg_restore_skipped']       = '%d Datei(en) übersprungen.';
$L['msg_restore_failed']        = '%d Datei(en) konnten nicht wiederhergestellt werden.';
$L['msg_restore_failed_generic'] = 'Die Wiederherstellung konnte nicht abgeschlossen werden.';
$L['msg_bin_deleted']           = '%d Datei(en) endgültig aus dem Papierkorb gelöscht.';
$L['msg_bin_emptied']           = 'Papierkorb geleert — %d Datei(en) endgültig gelöscht.';
$L['msg_bin_delete_failed']     = 'Die Dateien konnten nicht aus dem Papierkorb entfernt werden.';

// ─── Async delete / restore progress ─────────────────────────────────────────
$L['msg_delete_tick_failed']      = 'Der Löschvorgang ist unerwartet fehlgeschlagen. Bitte versuchen Sie es erneut.';
$L['msg_restore_tick_failed']     = 'Die Wiederherstellung ist unerwartet fehlgeschlagen. Bitte versuchen Sie es erneut.';

// ─── Delete / restore progress overlay ──────────────────────────────────────
$L['delete_phase_validating']     = 'Auswahl wird geprüft';
$L['delete_phase_deleting']       = 'Dateien werden in den Papierkorb verschoben';
$L['delete_phase_complete']       = 'Abgeschlossen';
$L['delete_phase_failed']         = 'Fehlgeschlagen';
$L['delete_phase_of']             = 'Schritt %d von %d';
$L['delete_items_of']             = '%s von %s Dateien';
$L['delete_completed']            = 'Fertig — %d Datei(en) in den Papierkorb verschoben';
$L['delete_redirect']             = 'Neuer Scan wird ausgeführt…';
$L['delete_error']                = 'Fehler beim Löschen';
$L['delete_btn_cancel']           = 'Abbrechen';
$L['delete_confirm']              = '%s (%s) in den Papierkorb verschieben?';
$L['delete_confirm_note']         = 'Dateien im Papierkorb lassen sich jederzeit wiederherstellen.';
$L['delete_confirm_btn']          = 'In den Papierkorb';

// ─── Recycle bin restore overlay ────────────────────────────────────────────
$L['restore_phase_restoring']     = 'Dateien werden wiederhergestellt';
$L['restore_phase_complete']      = 'Abgeschlossen';
$L['restore_phase_failed']        = 'Fehlgeschlagen';
$L['bin_restore_cancel']          = 'Abbrechen';
$L['bin_restore_error']           = 'Fehler bei der Wiederherstellung';
$L['bin_reloading']               = 'Wird neu geladen…';

// ─── Async progress: browser-side messages ───────────────────────────────────
$L['js_network_error']            = 'Netzwerkfehler';
$L['js_max_vars_delete']          = "Sie haben {count} Dateien ausgewählt, dieser Server kann pro Anfrage aber höchstens ~{limit} verarbeiten (PHP max_input_vars = {max}).\n\nNur die ersten ~{limit} Dateien werden gelöscht. Um alle Dateien zu verarbeiten, arbeiten Sie in kleineren Schritten oder bitten Sie Ihre Administration, max_input_vars in der php.ini zu erhöhen.\n\nFortfahren?";
$L['js_max_vars_restore']         = "Sie haben {count} Dateien ausgewählt, dieser Server kann pro Anfrage aber höchstens ~{limit} verarbeiten (PHP max_input_vars = {max}).\n\nNur die ersten ~{limit} Dateien werden wiederhergestellt. Um alle Dateien zu verarbeiten, arbeiten Sie in kleineren Schritten oder bitten Sie Ihre Administration, max_input_vars in der php.ini zu erhöhen.\n\nFortfahren?";

// ─── Async progress: server responses ────────────────────────────────────────
$L['ajax_unknown_action']         = 'Unbekannte Aktion';
$L['ajax_method_not_allowed']     = 'Methode nicht erlaubt';
$L['ajax_missing_job']            = 'Auftragsparameter fehlt';
$L['ajax_missing_parameters']     = 'Parameter fehlen';
$L['ajax_no_files_selected']      = 'Keine Dateien ausgewählt.';
$L['ajax_scan_or_file_not_found'] = 'Scan oder Datei nicht gefunden';
$L['ajax_job_not_found']          = 'Auftrag nicht gefunden oder abgelaufen';
$L['ajax_scan_in_progress']       = 'Es läuft bereits ein Scan.';
$L['ajax_scan_status_failed']     = 'Der Scan-Status konnte nicht abgefragt werden. Bitte laden Sie die Seite neu.';
$L['ajax_scan_lock_failed']       = 'Der Scan konnte nicht gesperrt werden. Bitte versuchen Sie es erneut.';
$L['ajax_scan_start_failed']      = 'Der Scan konnte nicht gestartet werden. Bitte versuchen Sie es erneut.';
$L['ajax_scan_resume_failed']     = 'Der Scan konnte nicht fortgesetzt werden. Bitte versuchen Sie es erneut.';
$L['ajax_scan_cancel_failed']     = 'Der Scan konnte nicht abgebrochen werden. Bitte versuchen Sie es erneut.';
$L['ajax_delete_in_progress']     = 'Es läuft bereits ein Löschvorgang.';
$L['ajax_delete_job_not_found']   = 'Löschauftrag nicht gefunden oder abgelaufen';
$L['ajax_delete_status_failed']   = 'Der Status des Löschvorgangs konnte nicht abgefragt werden. Bitte laden Sie die Seite neu.';
$L['ajax_delete_lock_failed']     = 'Der Löschvorgang konnte nicht gesperrt werden. Bitte versuchen Sie es erneut.';
$L['ajax_delete_start_failed']    = 'Der Löschvorgang konnte nicht gestartet werden. Bitte versuchen Sie es erneut.';
$L['ajax_delete_resume_failed']   = 'Der Löschvorgang konnte nicht fortgesetzt werden. Bitte versuchen Sie es erneut.';
$L['ajax_delete_cancel_failed']   = 'Der Löschvorgang konnte nicht abgebrochen werden. Bitte versuchen Sie es erneut.';
$L['ajax_restore_in_progress']    = 'Es läuft bereits eine Wiederherstellung.';
$L['ajax_restore_job_not_found']  = 'Wiederherstellungsauftrag nicht gefunden oder abgelaufen';
$L['ajax_restore_status_failed']  = 'Der Status der Wiederherstellung konnte nicht abgefragt werden. Bitte laden Sie die Seite neu.';
$L['ajax_restore_lock_failed']    = 'Die Wiederherstellung konnte nicht gesperrt werden. Bitte versuchen Sie es erneut.';
$L['ajax_restore_start_failed']   = 'Die Wiederherstellung konnte nicht gestartet werden. Bitte versuchen Sie es erneut.';
$L['ajax_restore_resume_failed']  = 'Die Wiederherstellung konnte nicht fortgesetzt werden. Bitte versuchen Sie es erneut.';
$L['ajax_restore_cancel_failed']  = 'Die Wiederherstellung konnte nicht abgebrochen werden. Bitte versuchen Sie es erneut.';

// ─── Uncertainty reasons: stylesheets nothing references ────────────────────
$L['rsn_unreferenced_stylesheet']       = 'Nichts verweist auf dieses Stylesheet, es wird also möglicherweise nicht verwendet. Es könnte aber auf eine Weise geladen werden, die File Inspector nicht erkennt (z. B. aus einem Bundle). Bitte vor dem Löschen prüfen.';
$L['rsn_via_unreferenced_stylesheet']   = 'Wird nur vom Stylesheet „%s“ verwendet, auf das nichts verweist. Wird dieses Stylesheet nicht verwendet, gilt das auch für diese Datei.';
