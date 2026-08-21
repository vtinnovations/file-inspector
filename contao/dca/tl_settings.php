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

use Contao\CoreBundle\DataContainer\PaletteManipulator;
use Vtinnovations\FileInspector\EventListener\SettingsPanelListener;

/*
 * The package's edition management, added to Contao → Settings.
 *
 * This is the one administrator-facing surface for it: there is no separate module page, no second
 * route and no other form that can change the stored record. The field name is package-prefixed so
 * several V&T packages can add their own section here without colliding.
 *
 * The section itself is drawn by SettingsPanelListener, which is wired through #[AsCallback] rather
 * than named here, so the rendering and its dependencies stay in the service container.
 *
 * The legend is prepended and shared: every V&T package adds its field to the same
 * "vtone_licence_legend" group, so all licence sections sit together in one fieldset at the top of
 * the Settings screen, above Contao's own legends, with the package name shown as the field's own
 * heading instead of a separate legend.
 */

PaletteManipulator::create()
    ->addLegend('vtone_licence_legend', null, PaletteManipulator::POSITION_PREPEND)
    ->addField(SettingsPanelListener::FIELD, 'vtone_licence_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('default', 'tl_settings');

$GLOBALS['TL_DCA']['tl_settings']['fields'][SettingsPanelListener::FIELD] = [
    'label' => &$GLOBALS['TL_LANG']['tl_settings'][SettingsPanelListener::FIELD],
    // Rendered entirely by the callback; nothing is written to the local configuration, because the
    // authoritative state is the signed record in var/, not a value an editor can type.
    'eval'  => ['doNotSaveEmpty' => true, 'tl_class' => 'clr'],
];
