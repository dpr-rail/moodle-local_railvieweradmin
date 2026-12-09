<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Part of the local_railvieweradmin plugin.
 *
 * @package    local_railvieweradmin
 * @copyright  dpr-rail
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_railvieweradmin;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/adminlib.php');

/**
 * Textfeld für die Overlay-Symbolliste. Die Datenbank (utf8, 3 Byte) kann Emojis jenseits der
 * Basisebene nicht speichern; sie werden deshalb als HTML-Zeichencode (&#x1F6A6;) abgelegt und beim
 * Anzeigen wieder in das Zeichen zurückgewandelt.
 */
class admin_setting_icons extends \admin_setting_configtextarea {

    /** Zeichen außerhalb der Basisebene (4 Byte) -> &#x...; */
    public static function encode(string $text): string {
        return preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', function($m) {
            return '&#x' . strtoupper(dechex(\core_text::utf8ord($m[0]))) . ';';
        }, $text);
    }

    /** &#x...; -> Zeichen. */
    public static function decode(string $text): string {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function get_setting() {
        $value = parent::get_setting();
        return $value === null ? null : self::decode($value);
    }

    public function write_setting($data) {
        return parent::write_setting(self::encode((string) $data));
    }
}
