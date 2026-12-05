<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_oksigeniafamily\local;

/**
 * People's names as they are compared: the same however they were typed (case, accents, spaces).
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class names {
    /**
     * A name as compared: in lower case, without accents, with one space between its words.
     *
     * @param string $name The name.
     * @return string
     */
    public static function fold(string $name): string {
        $name = \core_text::strtolower(\core_text::specialtoascii(trim($name)));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $name));
    }

    /**
     * Whether two first names can be one person's, as the school's data and an account write them: the same once folded
     * (case, accents), or one the start of the other («María» and «María José»). An empty one is never the same: an
     * address alone never links an adult to an account.
     *
     * @param string $one A first name.
     * @param string $other Another.
     * @return bool
     */
    public static function same_first(string $one, string $other): bool {
        $one = self::fold($one);
        $other = self::fold($other);
        if ($one === '' || $other === '') {
            return false;
        }

        return str_starts_with($one, $other) || str_starts_with($other, $one);
    }

    /**
     * Whether the school's data and an account can be one person, by their whole names. The surnames tell: the same, or
     * one of them all of the other's («Delgado» and «Delgado Sanchidrián»), in any order. The first name does not: many
     * people go by a name of every day that is not the one on their papers («Jesús Ruimán» and «Ruyman», Enrique, 5-12-2026).
     * Without surnames on one side, the first names, as same_first(), or a word in common («Jesús Ruimán» and «Ruyman»).
     * Words are compared folded, with «y» as «i» and without the little words of surnames («de», «del», «la»…).
     *
     * @param string $first The first name in the school's data.
     * @param string $last The surnames in the school's data.
     * @param string $otherfirst The account's first name.
     * @param string $otherlast The account's surnames.
     * @return bool
     */
    public static function same_person(string $first, string $last, string $otherfirst, string $otherlast): bool {
        $surnames = self::words($last);
        $othersurnames = self::words($otherlast);
        if ($surnames && $othersurnames) {
            return !array_diff($surnames, $othersurnames) || !array_diff($othersurnames, $surnames);
        }

        return self::same_first($first, $otherfirst) || (bool) array_intersect(self::words($first), self::words($otherfirst));
    }

    /**
     * The words of a name as same_person() compares them: folded, «y» as «i», without the little words of surnames and
     * without initials.
     *
     * @param string $name The name.
     * @return string[]
     */
    private static function words(string $name): array {
        $little = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'i', 'e', 'da', 'das', 'do', 'dos', 'di', 'van', 'von'];
        $words = [];
        foreach (explode(' ', self::fold($name)) as $word) {
            if (strlen($word) > 1 && !in_array($word, $little, true)) {
                $words[] = str_replace('y', 'i', $word);
            }
        }

        return array_values(array_unique($words));
    }
}
