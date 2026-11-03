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
$L['file']                      = 'file';
$L['files']                     = 'files';
$L['btn_cancel']                = '✕ Cancel';

// ─── Main module — navigation bar ─────────────────────────────────────────
$L['nav_rerun']                 = '↺ Re-run %s';
$L['nav_new_scan']              = '＋ New scan';
$L['nav_module']                = '🔍 File Inspector';
$L['nav_history']               = '🕐 History';
$L['nav_bin']                   = '🗑 Bin';
$L['page_title']                = 'File Inspector';

// ─── Landing page ────────────────────────────────────────────────────────────
$L['landing_title']             = 'File Inspector';
$L['landing_desc']              = 'Scan the upload directory and compare every file against all references found in the database, content fields, and source code. Choose a scan mode to get started.';
$L['mode_pill_fast']            = 'Recommended';
$L['mode_pill_slow']            = 'Thorough';
$L['mode_pill_pro']             = '🔒 Pro';
$L['mode_normal_label']           = 'Normal Scan';
$L['mode_deep_label']             = 'Deep Scan';
$L['mode_normal_desc']            = 'Checks file fields, page content, templates, your own code, stylesheets and every other database field that names a file. Fast and safe for large sites.';
$L['mode_deep_desc']              = 'Also scans PHP, Twig, JS, CSS and other source files, including dynamic references. Slower but finds more.';
$L['btn_start_scan']            = '▶ Start Scan';
$L['sync_scanning']             = 'Scanning your files…';

// ─── Landing dashboard (most recent scan recap) ──────────────────────────────
$L['dash_title']                = 'At a glance';
$L['dash_total_scans']          = 'Total scans';
$L['dash_referenced']           = 'Referenced';
$L['dash_uncertain']            = 'Uncertain';
$L['dash_no_refs']              = 'No references found';
$L['dash_savings']              = 'Potential savings';
$L['dash_last_scan']            = 'Last scan';
$L['dash_view_last']            = 'View last scan';
$L['empty_no_files_title']      = 'No files found';

// ─── Limitations panel (landing page) ────────────────────────────────────────
$L['info_title']                = 'How this scanner works &amp; its limitations';
$L['info_intro']                = 'The File Inspector uses <strong>static analysis</strong> — it reads your database, source files, and CSS imports to build a map of file references. It cannot execute your application, so some reference patterns are impossible to detect statically.';
$L['info_status_referenced']    = 'Referenced';
$L['info_status_referenced_desc'] = 'At least one confirmed reference was found: a DCA file-picker field, an insert tag, an HTML attribute, a CSS <code>url()</code> or <code>@import</code>, or a literal path in a source file. These files should <strong>not</strong> be deleted.';
$L['info_status_uncertain']     = 'Uncertain';
$L['info_status_uncertain_desc'] = 'No confirmed reference was found, but there are signs the file may still be in use — for example its name appears in source code in a <strong>dynamic or ambiguous</strong> context, or it is a stylesheet (or a font or image a stylesheet loads) that could be included in a way the scanner cannot see. Click <em>Details</em> for the exact reason and review manually before taking action.';
$L['info_status_no_refs']       = 'No References Found';
$L['info_status_no_refs_desc']  = 'No reference of any kind was detected. These are the primary candidates for cleanup — but a final manual review is always recommended before removing them.';
$L['info_cannot_detect']        = '<strong>The scanner cannot detect:</strong>';
$L['info_item_1']               = 'Paths constructed at runtime from variables or configuration values';
$L['info_item_2']               = 'Files referenced only by external systems (CDN, email campaigns, third-party apps)';
$L['info_item_3']               = 'UUIDs stored in custom tables without a DCA <code>fileTree</code> field definition';
$L['info_item_4']               = 'Files used in Contao extensions that implement non-standard reference storage';
$L['info_export_hint']          = 'When in doubt, create a ZIP export before deleting any file.';

// ─── Error / empty states ─────────────────────────────────────────────────
$L['error_scan_failed']         = 'The scan could not be completed.';
$L['msg_no_files']              = 'No files were found in the upload directory.';

// ─── Historical results banner ────────────────────────────────────────────
$L['historical_scan']           = 'Historical scan';
$L['historical_from']           = 'from';
$L['historical_completed_in']   = 'completed in';
$L['historical_run_fresh']      = 'Run a fresh scan ↗';

// ─── Stat cards (results page) ────────────────────────────────────────────
$L['stat_files_scanned']        = 'Files scanned';
$L['stat_referenced']           = 'Referenced';
$L['stat_uncertain']            = 'Uncertain';
$L['stat_no_refs']              = 'No references';
$L['stat_potential_savings']    = 'Potential savings';
$L['stat_skipped_sources']      = 'Source Files Skipped';
$L['stat_skipped_hint']         = 'Exceeded Deep Scan size limit';

// ─── Toolbar ─────────────────────────────────────────────────────────────────
$L['btn_select_all']            = 'All';
$L['btn_select_none']           = 'None';
$L['btn_select_unreferenced']   = 'Unreferenced';
$L['btn_select_uncertain']      = '+ Uncertain';
$L['toolbar_nothing_selected']  = 'Nothing selected';
$L['btn_zip_export']            = '📦 ZIP Export';
$L['btn_export_delete']         = '📦🗑 Export &amp; Delete';
$L['btn_delete_ellipsis']       = '🗑 Delete';

// ─── Uncertain warning box ────────────────────────────────────────────────
$L['warning_uncertain_label']   = 'UNCERTAIN';
$L['warning_uncertain_rest']    = 'file(s) in your selection. These may still be in use in a way the scanner cannot confirm — deleting them may break your site.';

// ─── Table headers ────────────────────────────────────────────────────────
$L['th_toggle_all']             = 'Toggle all';
$L['th_path']                   = 'File path';
$L['th_size']                   = 'Size';
$L['th_modified']               = 'Modified';
$L['th_status']                 = 'Status';

// ─── Results section & report docket ───────────────────────────────────────
$L['results_section_title']     = 'Findings';
$L['results_section_of']        = 'files';
$L['results_show_all']          = 'Show all %s files (%s more)';
$L['cb_select_file']            = 'Select %s';
$L['docket_eyebrow']            = 'File Inspector — Scan Report';
$L['docket_scan_label']         = 'Scan';

// ─── Detail toggle buttons & panels ──────────────────────────────────────
$L['btn_view_evidence']         = 'View Evidence (%d)';
$L['evidence_cap_total']        = '⋯ %d references total — showing first %d';
$L['evidence_capped']           = '⋯ evidence capped at %d items';
$L['btn_why_uncertain']         = 'Why uncertain?';
$L['detail_why_uncertain_hdr']  = 'Why uncertain?';
$L['btn_why']                   = 'Why?';
$L['why_no_refs_deep']          = '<strong>No references found</strong> after searching Contao database tables, PHP/Twig templates, source files, and CSS imports. This file is likely unused — verify it is not loaded by a third-party extension.';
$L['why_no_refs_normal']        = '<strong>No database references found</strong> in any Contao table or field. Run a <strong>Deep Scan</strong> to also check PHP/Twig templates, source files, and CSS imports.';
$L['rsn_files_share_name']      = '%d files share this name';
$L['rsn_capped']                = '⋯ capped at %d reasons';

// ─── Results legend ───────────────────────────────────────────────────────
$L['legend_referenced']         = 'Confirmed reference found — do not delete.';
$L['legend_uncertain']          = 'Possibly in use, but not confirmed — see Details, review before deleting.';
$L['legend_no_refs']            = 'No reference detected — safe deletion candidate.';

// ─── About / limitations panel (results page) ────────────────────────────
$L['about_title']               = 'About this scanner &amp; known limitations';
$L['about_intro']               = 'Results are produced by <strong>static analysis</strong> — the scanner reads your database, source files, and CSS imports without executing your application. Some reference patterns cannot be detected this way. <strong>Always review candidates manually and consider a ZIP export before deleting.</strong>';
$L['about_warning']             = 'The "No References Found" label does NOT mean a file is definitely unused.';
$L['about_cannot_detect']       = 'The scanner cannot detect:';
$L['about_item_1']              = 'Paths assembled at runtime from variables or configuration values (dynamic construction)';
$L['about_item_2']              = 'Files referenced only by external systems — CDN, email campaigns, third-party integrations';
$L['about_item_3']              = 'UUIDs stored in custom tables without a DCA <code>fileTree</code> field definition';
$L['about_item_4']              = 'Contao extensions that implement non-standard or undocumented file reference storage';
$L['about_item_5']              = 'Files added to the upload directory after the scan was run';
$L['about_deep_scan_note']      = 'Use <strong>Deep Scan</strong> to also check PHP, Twig, HTML, JavaScript/TypeScript, CSS/SCSS/LESS, and JSON/YAML/XML/SVG source files for partial-path and bare-filename references. Uncertain results from Deep Scan indicate files that warrant extra care.';

// ─── JS strings (output via json_encode into inline <script>) ────────────
$L['js_start_normal']           = '▶ Start Normal Scan';
$L['js_start_deep']             = '▶ Start Deep Scan';
$L['js_nothing_selected']       = 'Nothing selected';

// ─── Export & Delete page ─────────────────────────────────────────────────
$L['ed_page_title']             = 'Export &amp; Delete';
$L['ed_iframe_title']           = 'Export download';
$L['ed_success_title']          = 'Export created successfully.';
$L['ed_success_msg']            = 'A ZIP archive of the selected files has been downloaded to your computer. No files have been deleted yet.';
$L['ed_stat_files']             = 'Files selected';
$L['ed_stat_size']              = 'Total size';
$L['ed_download_auto']          = "Your download should start automatically. If it doesn't,";
$L['ed_download_link']          = 'click here to download the export';
$L['ed_warning_note']           = '⚠ Clicking <strong>Move Files to Bin</strong> removes the %d %s above from the filesystem and the file manager and moves them to the bin. You can restore them from the bin at any time, and you also keep the downloaded export as a backup.';
$L['btn_delete_files_now']      = '🗑 Move Files to Bin';
$L['js_confirm_ed']             = 'Move %d %s to the bin?';

// ─── Scan History page ────────────────────────────────────────────────────
$L['history_page_title']        = 'Scan History';
$L['history_n_scans']           = '%d scan recorded';
$L['history_n_scans_pl']        = '%d scans recorded';
$L['history_btn_new_scan']      = '▶ New Scan';

// ─── History — sort / filter / search controls ───────────────────────────────
$L['hist_search_ph']            = 'Search scans…';
$L['hist_filter_label']         = 'Mode';
$L['hist_filter_all']           = 'All';
$L['hist_filter_normal']        = 'Normal';
$L['hist_filter_deep']          = 'Deep';
$L['hist_sort_label']           = 'Sort';
$L['hist_sort_newest']          = 'Newest first';
$L['hist_sort_oldest']          = 'Oldest first';
$L['hist_sort_duration']        = 'Longest duration';
$L['hist_sort_unref']           = 'Most unreferenced';
$L['hist_no_matches']           = 'No scans match your filters';
$L['history_empty_title']       = 'No scans recorded yet';
$L['history_empty_msg']         = 'Run your first scan and the results will appear here automatically. Every scan is saved so you can compare results over time.';
$L['history_btn_start_first']   = '▶ Start first scan';
$L['history_lbl_files']         = 'files';
$L['history_lbl_referenced']    = 'referenced';
$L['history_lbl_uncertain']     = 'uncertain';
$L['history_lbl_unreferenced']  = 'unreferenced';
$L['history_btn_details']       = '↗ Details';
$L['history_file_missing']      = 'results file missing';
$L['history_delete']            = '🗑 Delete';
$L['history_delete_confirm']    = 'Delete scan #%d permanently? This cannot be undone.';

// ─── History auto-delete (retention) ──────────────────────────────────────────
$L['ret_enable']                = 'Automatically delete scans older than';
$L['ret_days']                  = 'days';
$L['ret_days_label']            = 'Number of days to keep scans';
$L['ret_save']                  = '💾 Save';
$L['ret_hint']                  = 'Applies after each scan and the daily cron. The most recent scan is always kept.';

// ─── Flash messages (backend notifications) ───────────────────────────────────
$L['msg_invalid_token']             = 'Invalid or expired request token. Please reload the page and try again.';
$L['msg_scan_invalid_id']           = 'Invalid scan id. Nothing was deleted.';
$L['msg_scan_deleted']              = 'Scan #%d deleted.';
$L['msg_scan_delete_failed']        = 'Could not delete scan: %s';
$L['msg_retention_saved']           = 'History retention settings saved.';
$L['msg_retention_failed']          = 'Could not save retention settings: %s';
$L['msg_scan_not_found']            = 'Scan record #%d not found.';
$L['msg_scan_not_found_results']    = 'Scan record #%d not found or its results file is missing.';
$L['msg_no_valid_files']            = 'No valid files found in the selection. The files may have already been deleted.';
$L['msg_no_valid_files_alt']        = 'No valid files found in the selection. They may have already been deleted.';
$L['msg_zip_failed']                = 'Could not create ZIP export: %s';
$L['msg_no_files_selected']         = 'No files selected. Please select at least one file before proceeding.';
$L['msg_too_many_files']            = 'Too many files selected (%d). The maximum batch size is %d. Please split the selection into smaller batches.';
$L['msg_no_files_deletion']         = 'No files found in the deletion request. Nothing was deleted.';
$L['msg_no_valid_remained']         = 'No valid files remained in the selection. Nothing was deleted (files may have already been removed).';
$L['msg_some_excluded']             = '%d selected item(s) were skipped (over the %d-file batch limit, outside the upload directory, or already gone).';
$L['msg_files_deleted']             = '%d file(s) (%s) moved to the recycle bin.';
$L['msg_files_deleted_export']      = '%d file(s) (%s) moved to the recycle bin. An export ZIP was downloaded before deletion.';
$L['msg_files_delete_failed']       = '%d file(s) could not be deleted. Check the deletion log at var/log/file_inspector/deletions.log for details.';
$L['msg_in_use_kept']               = '%d selected file(s) were not deleted because they are in use now: %s. Run a new scan to see the current state.';
$L['msg_in_use_more']               = '… and %d more';
$L['msg_minify_no_selection']       = 'No files selected. Nothing was minified.';
$L['msg_minify_no_valid']           = 'No valid CSS/JS files remained in the selection (they may have already been removed).';
$L['msg_minify_some_excluded']      = '%d selected item(s) were skipped (not a CSS/JS file, outside the upload directory, over the batch limit, or already gone).';
$L['msg_minify_done']               = '%d file(s) minified, saving %s.';
$L['msg_minify_skipped']            = '%d file(s) were already minimal and left unchanged.';
$L['msg_minify_some_failed']        = '%d file(s) could not be minified. Check var/log/file_inspector/minify.log for details.';
$L['msg_minify_broken']             = '%s was not minified because it looks broken (%s). Fix the file, then try again.';
$L['msg_images_no_selection']       = 'No files selected. Nothing was converted.';
$L['msg_images_no_target']          = 'Please choose a target format.';
$L['msg_images_no_valid']           = 'No valid image files remained in the selection (they may already be in the target format, already gone, or outside the upload directory).';
$L['msg_images_some_excluded']      = '%d selected item(s) were skipped (not an image, already in the target format, outside the upload directory, over the batch limit, or already gone).';
$L['msg_images_done']               = '%d file(s) converted to %s.';
$L['msg_images_skipped_collision']  = '%d file(s) were skipped because a file already exists at the target path.';
$L['msg_images_some_failed']        = '%d file(s) could not be converted. Check var/log/file_inspector/image_optimization.log for details.';
$L['msg_export_store_failed']       = 'Could not store the export: %s';
$L['msg_export_not_found']          = 'Export not found or it has expired. Please run Export & Delete again.';
$L['msg_export_session_expired']    = 'The export session has expired or could not be found. No files were deleted. Please run Export & Delete again.';
$L['msg_export_cancelled']          = 'Export & Delete cancelled. No files were deleted.';
$L['msg_usage_file_not_found']      = 'That file was not found in the latest scan results.';
$L['msg_ignore_saved']              = 'Ignore rules saved successfully.';
$L['msg_settings_save_failed']      = 'Could not save settings: %s';
$L['msg_settings_reset']            = 'Settings reset to defaults.';
$L['msg_settings_reset_failed']     = 'Could not reset settings: %s';
$L['msg_generic_error_detail']      = 'please try again or check the server logs';
$L['msg_scan_tick_failed']          = 'The scan failed unexpectedly; please try again.';

// ─── Ignore-rule validation errors ────────────────────────────────────────────
$L['val_path_traversal']            = 'Path traversal not allowed';
$L['val_folder_too_long']           = 'Too long (max %d characters)';
$L['val_ext_empty']                 = 'Extension cannot be empty';
$L['val_ext_too_long']              = 'Too long (max %d characters)';
$L['val_folder_empty']              = 'Folder cannot be empty';
$L['val_control_char']              = 'Invalid character (control character)';
$L['val_ext_chars']                 = 'Invalid characters — allowed: letters, digits, -, _, *, ?, [ ] and dots between parts (e.g. tar.gz)';

// ─── Scan Detail page ─────────────────────────────────────────────────────
$L['detail_title']              = 'Scan #%d';
$L['detail_started']            = '📅 Started: %s';
$L['detail_finished']           = '🏁 Finished: %s';
$L['detail_duration_label']     = '⏱ Duration: %s s';
$L['detail_btn_view_results']   = '↗ View Results';
$L['detail_btn_results_na']     = 'Results unavailable';
$L['detail_results_na_tooltip'] = 'Results file not found on disk';

$L['detail_stat_total']         = 'Total Files';
$L['detail_stat_total_sub']     = 'scanned in upload dir';
$L['detail_stat_referenced']    = 'Referenced';
$L['detail_stat_referenced_sub'] = 'confirmed references found';
$L['detail_stat_uncertain']     = 'Uncertain';
$L['detail_stat_uncertain_sub'] = 'possible references — review first';
$L['detail_stat_no_refs']       = 'No References Found';
$L['detail_stat_no_refs_sub']   = 'candidates for review';
$L['detail_stat_savings']       = 'Potential Savings';
$L['detail_stat_savings_sub']   = 'if all candidates deleted';
$L['detail_stat_skipped']       = 'Skipped Sources';
$L['detail_stat_skipped_sub']   = '%s over size limit';
$L['detail_stat_duration']      = 'Duration';
$L['detail_stat_dur_normal']    = 'normal scan';
$L['detail_stat_dur_deep']      = 'deep scan';

$L['detail_savings_title']      = '%s of potential storage savings';
$L['detail_savings_desc']       = '%d %s with no references found. Review the full results before deleting — static analysis cannot detect every reference type.';
$L['detail_btn_view_select']    = 'View &amp; Select Files';

$L['detail_panel_scan']         = 'Scan Details';
$L['detail_kv_scan_id']         = 'Scan ID';
$L['detail_kv_mode']            = 'Mode';
$L['detail_kv_status']          = 'Status';
$L['detail_kv_operator']        = 'Operator';
$L['detail_operator_system']    = 'system';
$L['detail_kv_results_file']    = 'Results file';
$L['detail_results_present']    = '✓ Present';
$L['detail_results_missing']    = '✗ Missing';

$L['detail_panel_timing']       = 'Timing';
$L['detail_kv_started']         = 'Started at';
$L['detail_kv_finished']        = 'Finished at';
$L['detail_kv_duration']        = 'Duration';
$L['detail_kv_total_files']     = 'Total files';
$L['detail_kv_skipped']         = 'Skipped sources';

$L['detail_panel_config']       = 'Scan Configuration at Time of Run';
$L['detail_cfg_mode']           = 'Scan Mode';
$L['detail_cfg_folders']        = 'Ignored Folder Suffixes';
$L['detail_cfg_extensions']     = 'Ignored Extensions';
$L['detail_cfg_none']           = 'none';
$L['detail_cfg_max_size']       = 'Max Source File Size';
$L['detail_cfg_max_size_hint']  = 'source files over this limit are skipped';
$L['detail_cfg_recorded_at']    = 'Config Recorded At';

$L['detail_no_config']          = 'ℹ No configuration snapshot available for this scan — it was saved before the metadata feature was added.';
$L['detail_active_rules_title']     = 'Currently Active Ignore Rules';
$L['detail_active_rules_configure'] = 'Configure';
$L['detail_active_rules_changed']   = 'changed';
$L['detail_active_rules_diff']      = 'The active ignore rules differ from the configuration used for this scan. A new scan would use different rules and may produce different results.';
$L['detail_btn_view_full']      = '↗ View Full Results';
$L['detail_results_deleted']    = '✗ The full results file for this scan is no longer on disk. It may have been deleted by the retention policy or manually removed.';

// ─── Evidence Viewer modal ───────────────────────────────────────────────────
$L['ev_btn_details']          = 'Details';
$L['ev_modal_title']          = 'File Evidence';
$L['ev_close']                = 'Close';
$L['ev_file_status']          = 'Status';
$L['ev_file_size']            = 'Size';
$L['ev_file_modified']        = 'Last modified';
$L['ev_uuid']                 = 'DBAFS UUID';
$L['ev_section_evidence']     = 'References found';
$L['ev_section_uncertainty']  = 'Uncertainty indicators';
$L['ev_section_no_refs']      = 'Analysis result';
$L['ev_total_hint']           = 'Showing %d of %d total references (capped)';
$L['ev_rsn_candidates']       = '%d files share this filename';
$L['ev_no_refs_body']         = 'No references of any kind were discovered during this scan. This file is a candidate for deletion — verify it is not loaded dynamically or by an external system before removing it.';
$L['ev_loading']              = 'Loading evidence…';
$L['ev_error']                = 'Could not load evidence data. Please try again.';
$L['ev_confidence_high']      = 'High confidence — confirmed reference found';
$L['ev_confidence_uncertain'] = 'Uncertain — review carefully before deleting';
$L['ev_confidence_none']      = 'No references detected — deletion candidate';

// Evidence Viewer — plain-language reference descriptions
$L['ev_kind_dca_file_field']  = 'Chosen in a file-selection field';
$L['ev_kind_insert_tag']      = 'Inserted with a file insert-tag';
$L['ev_kind_html_attribute']  = 'Linked or embedded in page content';
$L['ev_kind_css_url']         = 'Referenced from a stylesheet';
$L['ev_kind_css_import']      = 'Imported by a stylesheet';
$L['ev_kind_bare_path']       = 'Mentioned by its file path';
$L['ev_kind_db_path']         = 'Stored as a file path in a database field';
$L['ev_kind_db_uuid']         = 'Stored by its UUID in a database field';
$L['ev_kind_default']         = 'Reference found';
$L['ev_kind_in_source']       = '%s (in a template / source file)';

// ─── Evidence Viewer — concise "Type" badges ─────────────────────────────────
$L['ev_type_database']        = 'Database';
$L['ev_type_css']             = 'CSS';
$L['ev_type_php']             = 'PHP';
$L['ev_type_twig']            = 'Twig';
$L['ev_type_html']            = 'HTML';
$L['ev_type_js']              = 'JavaScript';
$L['ev_type_json']            = 'JSON';
$L['ev_type_yaml']            = 'YAML';
$L['ev_type_xml']             = 'XML';
$L['ev_type_source']          = 'Source file';
$L['ev_type_webp']            = 'WebP';
$L['ev_type_avif']            = 'AVIF';
$L['ev_type_ico']             = 'ICO';
$L['ev_type_svg']             = 'SVG';
$L['ev_type_bmp']             = 'BMP';
$L['ev_type_gif']             = 'GIF';
$L['ev_type_png']             = 'PNG';
$L['ev_type_jpg']             = 'JPG';
$L['ev_type_jpeg']            = 'JPEG';

$L['ev_loc_in_file']          = 'In file “%s”';
$L['ev_loc_in_file_line']     = 'In file “%s”, line %s';
$L['ev_loc_db_field']         = '%s → “%s” field';
$L['ev_loc_db_field_id']      = '%s → “%s” field (record #%s)';
$L['ev_loc_parent_chain']     = ' · in %s';
$L['ev_loc_parent_generic']   = 'parent record #%d';

$L['ev_tech_details']         = 'Technical details';
$L['ev_tech_source']          = 'Source:';
$L['ev_tech_match_type']      = 'Match type:';
$L['ev_tech_value']           = 'Matched value:';

// Friendly names for database tables shown in the Evidence Viewer. Add your
// own custom tables here so operators see a recognisable label instead of the
// raw "tl_*" name. Anything not listed falls back to a prettified table name.
$L['table_names'] = [
    'tl_content'         => 'Page content',
    'tl_article'         => 'Article',
    'tl_page'            => 'Page',
    'tl_news'            => 'News article',
    'tl_news_archive'    => 'News archive',
    'tl_calendar_events' => 'Calendar event',
    'tl_faq'             => 'FAQ',
    'tl_module'          => 'Front end module',
    'tl_form'            => 'Form',
    'tl_form_field'      => 'Form field',
    'tl_member'          => 'Member',
    'tl_user'            => 'Back end user',
    'tl_files'           => 'File',
    'tl_layout'          => 'Page layout',
    'tl_theme'           => 'Theme',
    'tl_style_sheet'     => 'Style sheet',
    'tl_tc_product'      => 'Product',
];

// ─── Ignore Rules Settings page ──────────────────────────────────────────────
$L['nav_settings']               = '⚙ Ignore Rules';
$L['settings_page_title']        = 'Ignore Rule Settings';
$L['settings_sub']               = 'Files and folders matching these rules are excluded from all scans. Changes take effect on the next scan run.';
$L['settings_badge_custom']      = 'custom';
$L['settings_badge_default']     = 'defaults';
$L['settings_badge_default_entry'] = 'default';
$L['settings_badge_glob']        = 'wildcard';
$L['settings_remove_entry']      = 'Remove';
$L['settings_notice_php']        = '<strong>PHP, PHAR, and PHTML files are excluded by default</strong> to prevent accidentally deleting executable source code. Remove them only if you understand the implications.';
$L['settings_section_folders']   = 'Ignored Folders';
$L['settings_section_extns']     = 'Ignored Extensions';
$L['settings_active_label']      = 'Active entries';
$L['settings_empty_notice']      = 'No entries — all folders will be scanned';
$L['settings_empty_ext_notice']  = 'No entries — all file types will be scanned';
$L['settings_add_folder']        = 'Add folder name or pattern…';
$L['settings_add_ext']           = 'Add extension (without dot)…';
$L['settings_add_btn']           = '+ Add';
$L['settings_folders_desc']      = 'One folder per entry, case-insensitive. A plain name such as <code>archive</code> or <code>old stuff</code> skips every folder with that name, at any depth (<code>files/archive/**</code>, <code>files/2024/Archive/**</code>). A path such as <code>Bilder/Archiv</code> skips exactly that folder below <code>files/</code>. Wildcards <code>*</code>, <code>?</code> and <code>[…]</code> work per folder name.';
$L['settings_extns_desc']        = 'Enter extensions <strong>without</strong> a leading dot (e.g., <code>php</code>, not <code>.php</code>); case does not matter. Double extensions such as <code>tar.gz</code> work, and so do wildcards like <code>ph*</code>.';
$L['settings_wildcard_hint']     = '<strong>Wildcard patterns</strong> are supported: <code>*</code> matches any sequence of characters, <code>?</code> matches a single character, <code>[abc]</code> matches a character class. Regex patterns are not yet supported.';
$L['settings_wc_star']           = 'any suffix';
$L['settings_wc_star2']          = 'contains word';
$L['settings_wc_q']              = 'single char';
$L['settings_wc_range']          = 'starts with digit';
$L['settings_btn_save']          = '💾 Save Settings';
$L['settings_btn_reset']         = '↺ Reset to Defaults';
$L['settings_confirm_reset']     = 'Reset all ignore rules to defaults? All custom settings will be lost.';
$L['settings_group_scanning']   = 'Scanning';

// ── File Usage Explorer ───────────────────────────────────────────────────────
$L['nav_usage']                   = '🔎 Usage Explorer';
$L['usage_page_title']            = 'File Usage Explorer';
$L['usage_intro']                 = 'Pick a file to see exactly where it is used and jump straight to the record you need to edit. Results come from the most recent scan — nothing is re-scanned.';
$L['usage_no_scan_title']         = 'No scan data yet';
$L['usage_no_scan_sub']           = 'Please run a scan first. Once a scan has completed, you can explore where each file is used here.';
$L['usage_run_scan_btn']          = '▶ Run a scan';
$L['usage_search_label']          = 'Search by file name or path';
$L['usage_search_placeholder']    = 'e.g. logo.png or files/images/';
$L['usage_search_btn']            = '🔎 Search';
$L['usage_search_hint']           = 'Type part of a file name or path, then choose a file below.';
$L['usage_results_heading']       = 'Matching files';
$L['usage_results_empty']         = 'No files in the latest scan match your search.';
$L['usage_browse_heading']        = 'Files in the latest scan';
$L['usage_col_file']              = 'File';
$L['usage_col_size']              = 'Size';
$L['usage_col_usage']             = 'Usage';
$L['usage_col_actions']           = 'Actions';
$L['usage_col_action']            = '';
$L['usage_btn_view']              = 'View usage →';
$L['usage_used_in_one']           = 'Used in 1 location';
$L['usage_used_in_many']          = 'Used in %s locations';
$L['usage_unused']                = 'No references found';
$L['usage_more_files']            = 'Showing the first %s files. Refine your search to narrow the list.';
$L['usage_section_info']          = 'File Information';
$L['usage_section_summary']       = 'Usage Summary';
$L['usage_section_db']            = 'Database References';
$L['usage_section_templates']     = 'Template References';
$L['usage_section_source']        = 'Source Code References';
$L['usage_info_path']             = 'File path';
$L['usage_info_size']             = 'File size';
$L['usage_info_modified']         = 'Modified';
$L['usage_info_missing']          = 'This file no longer exists on disk (data is from the last scan).';
$L['usage_summary_total']         = 'Total known usages';
$L['usage_summary_db']            = 'Database references';
$L['usage_summary_templates']     = 'Template references';
$L['usage_summary_source']        = 'Source code references';
$L['usage_summary_capped']        = 'The scanner records up to %s examples per file; the total count may be higher.';
$L['usage_db_record']             = 'Record';
$L['usage_db_table']              = 'Table';
$L['usage_db_title']              = 'Title';
$L['usage_db_edit']               = '✎ Edit ↗';
$L['usage_db_edit_hint']          = 'Opens in a new tab';
$L['usage_edit_link_label']       = 'Edit (opens in a new tab)';
$L['usage_db_none']               = 'No database references for this file.';
$L['usage_hierarchy_heading']     = 'Where to find it';
$L['usage_tpl_none']              = 'No template references for this file.';
$L['usage_tpl_full']             = 'Full path';
$L['usage_tpl_relative']          = 'Relative path';
$L['usage_tpl_line']              = 'line %s';
$L['usage_copy_path']             = '⧉ Copy path';
$L['usage_copied']                = 'Copied!';
$L['usage_copy_prompt']           = 'Copy path:';
$L['usage_src_none']              = 'No source code references for this file.';
$L['usage_back_to_search']        = 'Back to search';
$L['usage_view_btn']              = '🔎 View usage';

// ─── Minify CSS/JS ───────────────────────────────────────────────────────────
$L['nav_minify']                  = '🗜 Minify';
$L['minify_page_title']           = 'Minify CSS & JS Files';
$L['minify_intro']                = 'Every .css and .js file in your upload directory, regardless of whether it is currently referenced. Selected files are minified in place — the original content is replaced, no new file is created. The original is backed up internally first, so a bad result can be recovered manually.';
$L['minify_empty_title']          = 'No CSS or JS files found';
$L['minify_empty_sub']            = 'Nothing to minify yet — upload some .css or .js files first.';
$L['minify_select_all']           = 'Select all';
$L['minify_select_file']          = 'Select %s';
$L['minify_nothing_selected']     = 'Nothing selected';
$L['minify_file_singular']        = 'file selected';
$L['minify_files_plural']         = 'files selected';
$L['minify_btn_submit']           = '🗜 Minify selected files';
$L['minify_badge_already']        = '✓ already minified';
$L['minify_search_placeholder']   = 'Search by file name or path…';
$L['minify_folder_all']           = 'All folders';
$L['minify_no_matches']           = 'No files match your search/filter.';

// ─── Image Optimization ───────────────────────────────────────────────────────
$L['nav_images']                  = '🖼 Optimize Images';
$L['images_page_title']           = 'Optimize Images';
$L['images_intro']                = 'Every image file in your upload directory. Selected files are converted to a new file in your chosen format at the same location — the original is never modified, replaced, or deleted.';
$L['images_empty_title']          = 'No image files found';
$L['images_empty_sub']            = 'Nothing to convert yet — upload some image files first.';
$L['images_select_all']           = 'Select all';
$L['images_select_file']          = 'Select %s';
$L['images_nothing_selected']     = 'Nothing selected';
$L['images_file_singular']        = 'file selected';
$L['images_files_plural']         = 'files selected';
$L['images_btn_submit']           = '🖼 Convert selected files';
$L['images_target_label']         = 'Convert to:';
$L['images_target_webp']          = 'WebP';
$L['images_target_avif']          = 'AVIF';
$L['images_target_ico']           = 'ICO';
$L['images_dimensions']           = '%d × %d px';
$L['images_search_placeholder']   = 'Search by file name or path…';
$L['images_folder_all']           = 'All folders';
$L['images_no_matches']           = 'No files match your search/filter.';
$L['images_reason_webp']          = 'Requires GD or Imagick built with WebP support, not available on this server.';
$L['images_reason_avif']          = 'Requires GD or Imagick built with AVIF support, not available on this server.';
$L['images_reason_svg_source']    = 'Requires the Imagick extension with SVG support, not available on this server.';
$L['images_reason_same_format']   = 'Already a %s file — pick a different target format.';
$L['images_reason_collision']     = '%s already exists — delete it first to reconvert.';

// ── Async scan progress UI ────────────────────────────────────────────────────
$L['async_phase_collecting_refs']       = 'Collecting references';
$L['async_phase_building_css']          = 'Building CSS dependency graph';
$L['async_phase_scanning_files']        = 'Scanning upload directory';
$L['async_phase_analysing_uncertainty'] = 'Analysing uncertainty';
$L['async_phase_finalising']            = 'Saving results';
$L['async_phase_complete']              = 'Complete';
$L['async_phase_failed']                = 'Scan failed';
$L['async_phase_of']                    = 'Phase %d of %d';
$L['async_items_of']                    = '%s of %s';
$L['async_files_label']                 = 'files processed';
$L['async_sources_label']               = 'source files analysed';
$L['async_btn_cancel']                  = 'Cancel Scan';
$L['async_btn_resume']                  = 'Resume Scan';
$L['async_btn_new_scan']                = 'Start New Scan';
$L['async_conflict_title']              = 'A scan is already in progress';
$L['async_conflict_msg']                = 'Another scan is running. You can resume tracking it or cancel it and start a new one.';
$L['async_error_title']                 = 'Scan error';
$L['async_error_generic']               = 'An error occurred during the scan. See the error message below.';
$L['async_completed_redirect']          = 'Scan complete — loading results…';

// ── Licence notices ────────────────────────────────────────────────────────
// The licence itself is managed under Contao → Settings; these are only the refusals shown when
// the module is opened without the entitlement a page or action needs.
$L['lic_notice_no_license']     = 'This plugin requires a licence. Activate it under Contao → Settings → File Inspector Licence management.';
$L['lic_notice_pro_required']   = 'This feature requires a Pro licence. Manage your licence under Contao → Settings → File Inspector Licence management.';
$L['nav_license']               = '🔑 Licence';

// ─── Recycle bin ───────────────────────────────────────────────────────────
$L['bin_page_title']            = 'Recycle Bin';
$L['bin_n_files']               = '%d file in the bin';
$L['bin_n_files_pl']            = '%d files in the bin';
$L['bin_intro']                 = 'Deleted files are kept here until you remove them. Restoring a file returns it to its original location and reinstates its file-manager record, so existing references keep working.';
$L['bin_empty_title']           = 'The bin is empty';
$L['bin_empty_msg']             = 'Files you delete with the cleanup tools will appear here and can be restored.';
$L['bin_select_all']            = 'Select all';
$L['bin_select_file']           = 'Select %s';
$L['bin_btn_restore_sel']       = '↩ Restore selected';
$L['bin_btn_delete_sel']        = '🗑 Delete selected';
$L['bin_btn_empty']             = '🗑 Empty bin';
$L['bin_btn_restore']           = '↩ Restore';
$L['bin_btn_delete']            = '🗑 Delete';
$L['bin_bytes_missing']         = 'file data missing';
$L['bin_status_referenced']     = 'was referenced';
$L['bin_status_uncertain']      = 'uncertain';
$L['bin_status_unreferenced']   = 'no references';
$L['bin_status_replaced']       = 'replaced by a restore';
$L['bin_empty_confirm']         = 'Permanently delete ALL files in the bin? This cannot be undone.';
$L['bin_delete_confirm']        = 'Permanently delete the selected files? This cannot be undone.';
$L['bin_delete_one_confirm']    = 'Permanently delete this file? This cannot be undone.';

// ─── Restore conflict resolution ───────────────────────────────────────────
$L['cf_page_title']             = 'Resolve restore conflicts';
$L['cf_intro']                  = '%d of the selected files already exist at their original location. Choose whether to replace what is there now or skip the restore. Non-conflicting files will be restored either way. A replaced file is moved to the recycle bin, so you can still get it back.';
$L['cf_apply_all']              = 'Apply to all:';
$L['cf_replace_all']            = 'Replace all';
$L['cf_skip_all']               = 'Skip all';
$L['cf_replace']                = '♻ Replace existing';
$L['cf_skip']                   = '⏭ Skip';
$L['cf_btn_restore']            = '↩ Restore';

// ─── Recycle-bin flash messages ────────────────────────────────────────────
$L['msg_bin_no_selection']      = 'No files selected.';
$L['msg_restore_done']          = '%d file(s) restored.';
$L['msg_restore_skipped']       = '%d file(s) skipped.';
$L['msg_restore_failed']        = '%d file(s) could not be restored.';
$L['msg_restore_failed_generic'] = 'The restore could not be completed.';
$L['msg_bin_deleted']           = '%d file(s) permanently deleted from the bin.';
$L['msg_bin_emptied']           = 'Bin emptied — %d file(s) permanently deleted.';
$L['msg_bin_delete_failed']     = 'The files could not be removed from the bin.';

// ─── Async delete / restore progress ─────────────────────────────────────────
$L['msg_delete_tick_failed']      = 'The delete operation failed unexpectedly; please try again.';
$L['msg_restore_tick_failed']     = 'The restore operation failed unexpectedly; please try again.';

// ─── Delete / restore progress overlay ──────────────────────────────────────
$L['delete_phase_validating']     = 'Validating selection';
$L['delete_phase_deleting']       = 'Moving files to recycle bin';
$L['delete_phase_complete']       = 'Complete';
$L['delete_phase_failed']         = 'Failed';
$L['delete_phase_of']             = 'Step %d of %d';
$L['delete_items_of']             = '%s of %s files';
$L['delete_completed']            = 'Done — %d file(s) moved to bin';
$L['delete_redirect']             = 'Running a fresh scan…';
$L['delete_error']                = 'Delete error';
$L['delete_btn_cancel']           = 'Cancel';
$L['delete_confirm']              = 'Move %s (%s) to the bin?';
$L['delete_confirm_note']         = 'Files in the bin can be restored at any time.';
$L['delete_confirm_btn']          = 'Move to bin';

// ─── Recycle bin restore overlay ────────────────────────────────────────────
$L['restore_phase_restoring']     = 'Restoring files';
$L['restore_phase_complete']      = 'Complete';
$L['restore_phase_failed']        = 'Failed';
$L['bin_restore_cancel']          = 'Cancel';
$L['bin_restore_error']           = 'Restore error';
$L['bin_reloading']               = 'Reloading…';

// ─── Async progress: browser-side messages ───────────────────────────────────
$L['js_network_error']            = 'Network error';
$L['js_max_vars_delete']          = "You selected {count} files, but this server can process at most ~{limit} per request (PHP max_input_vars = {max}).\n\nOnly the first ~{limit} files will be deleted. To process all files, work in smaller batches or ask your administrator to raise max_input_vars in php.ini.\n\nContinue?";
$L['js_max_vars_restore']         = "You selected {count} files, but this server can process at most ~{limit} per request (PHP max_input_vars = {max}).\n\nOnly the first ~{limit} files will be restored. To process all files, work in smaller batches or ask your administrator to raise max_input_vars in php.ini.\n\nContinue?";

// ─── Async progress: server responses ────────────────────────────────────────
$L['ajax_unknown_action']         = 'Unknown action';
$L['ajax_method_not_allowed']     = 'Method Not Allowed';
$L['ajax_missing_job']            = 'Missing job parameter';
$L['ajax_missing_parameters']     = 'Missing parameters';
$L['ajax_no_files_selected']      = 'No files selected.';
$L['ajax_scan_or_file_not_found'] = 'Scan or file not found';
$L['ajax_job_not_found']          = 'Job not found or expired';
$L['ajax_scan_in_progress']       = 'A scan is already in progress.';
$L['ajax_scan_status_failed']     = 'Could not check scan status; please reload the page.';
$L['ajax_scan_lock_failed']       = 'Could not acquire scan lock; please try again.';
$L['ajax_scan_start_failed']      = 'Could not start the scan; please try again.';
$L['ajax_scan_resume_failed']     = 'Could not resume the scan; please try again.';
$L['ajax_scan_cancel_failed']     = 'Could not cancel the scan; please try again.';
$L['ajax_delete_in_progress']     = 'A delete operation is already in progress.';
$L['ajax_delete_job_not_found']   = 'Delete job not found or expired';
$L['ajax_delete_status_failed']   = 'Could not check delete status; please reload the page.';
$L['ajax_delete_lock_failed']     = 'Could not acquire delete lock; please try again.';
$L['ajax_delete_start_failed']    = 'Could not start the delete operation; please try again.';
$L['ajax_delete_resume_failed']   = 'Could not resume the delete operation; please try again.';
$L['ajax_delete_cancel_failed']   = 'Could not cancel the delete operation; please try again.';
$L['ajax_restore_in_progress']    = 'A restore operation is already in progress.';
$L['ajax_restore_job_not_found']  = 'Restore job not found or expired';
$L['ajax_restore_status_failed']  = 'Could not check restore status; please reload the page.';
$L['ajax_restore_lock_failed']    = 'Could not acquire restore lock; please try again.';
$L['ajax_restore_start_failed']   = 'Could not start the restore operation; please try again.';
$L['ajax_restore_resume_failed']  = 'Could not resume the restore operation; please try again.';
$L['ajax_restore_cancel_failed']  = 'Could not cancel the restore operation; please try again.';

// ─── Uncertainty reasons: stylesheets nothing references ────────────────────
$L['rsn_unreferenced_stylesheet']       = 'Nothing references this stylesheet, so it may be unused. It could still be loaded in a way File Inspector cannot detect (for example from a bundle). Check before deleting.';
$L['rsn_via_unreferenced_stylesheet']   = 'Only used by the stylesheet "%s", which nothing references. If that stylesheet is unused, this file is too.';
