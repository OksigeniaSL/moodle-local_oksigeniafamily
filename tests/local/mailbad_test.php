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
 * Tests for the adults whose mail does not reach them.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_oksigeniafamily\local;

use local_oksigeniafamily\api;

/**
 * Tests for the adults whose mail does not reach them: the mark, the round, a new address, the list, «Your work» and
 * what the household gives. Example data.
 *
 * @covers \local_oksigeniafamily\local\mailbad
 */
#[\PHPUnit\Framework\Attributes\CoversClass(mailbad::class)]
final class mailbad_test extends \advanced_testcase {
    /**
     * A bounce marks every active adult with that address, their own or, without one, their account's; another address,
     * someone who left and a closed family are not touched, and an address that receives again takes the mark off.
     */
    public function test_mark(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $family = api::create_family();
        $marta = api::add_adult($family, ['firstname' => 'Marta', 'lastname' => 'Gil', 'email' => 'Marta@Example.com']);
        $luis = api::add_adult($family, ['firstname' => 'Luis', 'lastname' => 'Gil', 'email' => 'luis@example.com']);
        $account = $gen->create_user(['email' => 'marta@example.com', 'alternatename' => '']);
        $other = api::create_family();
        $byaccount = api::add_adult($other, ['firstname' => 'Marta', 'lastname' => 'Gil', 'userid' => $account->id]);
        $left = api::add_adult($other, ['firstname' => 'Eva', 'lastname' => 'Mora', 'email' => 'marta@example.com']);
        api::remove_adult($left);

        $state = ['event' => 'bounce', 'reason' => '550 5.1.1 The email account does not exist', 'time' => 1764900000];
        $this->assertSame(2, mailbad::mark(' MARTA@example.com ', $state));
        $row = $DB->get_record('local_oksigeniafamily_adult', ['id' => $marta]);
        $this->assertSame('marta@example.com', $row->mailbad);
        $this->assertSame('bounce', $row->mailbadevent);
        $this->assertSame('550 5.1.1 The email account does not exist', $row->mailbadwhy);
        $this->assertEquals(1764900000, $row->mailbadtime);
        $this->assertSame('marta@example.com', $DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $byaccount]));
        $this->assertNull($DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $luis]));
        $this->assertNull($DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $left]));

        // The same again changes nothing; something else that Marandu says is not a bad address marks nobody.
        $this->assertSame(0, mailbad::mark('marta@example.com', $state));
        $this->assertSame(0, mailbad::mark('luis@example.com', ['event' => 'failed', 'reason' => 'refused: DMARC']));

        // It receives again.
        $this->assertSame(2, mailbad::mark('marta@example.com', null));
        $this->assertSame(0, $DB->count_records_select('local_oksigeniafamily_adult', 'mailbad IS NOT NULL'));
    }

    /**
     * A new address in the school's data takes the mark off at once; a change of name keeps it.
     */
    public function test_new_address(): void {
        global $DB;
        $this->resetAfterTest();

        $family = api::create_family();
        $adult = api::add_adult($family, ['firstname' => 'Marta', 'lastname' => 'Gil', 'email' => 'marta@example.com']);
        mailbad::mark('marta@example.com', ['event' => 'spam', 'reason' => '', 'time' => 1764900000]);

        api::update_adult($adult, ['usename' => 'Mavi']);
        $this->assertSame('spam', $DB->get_field('local_oksigeniafamily_adult', 'mailbadevent', ['id' => $adult]));

        // Nobody has heard of the new address as bad: it is taken as one that receives.
        api::update_adult($adult, ['email' => 'marta.gil@example.com']);
        $row = $DB->get_record('local_oksigeniafamily_adult', ['id' => $adult]);
        $this->assertNull($row->mailbad);
        $this->assertNull($row->mailbadevent);
        $this->assertNull($row->mailbadwhy);
        $this->assertNull($row->mailbadtime);
    }

    /**
     * The round asks each address once and puts or takes off the marks, also of an adult whose address changed without
     * passing through Family (their account's).
     */
    public function test_sweep(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $family = api::create_family();
        $marta = api::add_adult($family, ['firstname' => 'Marta', 'lastname' => 'Gil', 'email' => 'marta@example.com']);
        $twin = api::add_adult(api::create_family(), ['firstname' => 'Marta', 'lastname' => 'Gil', 'email' => 'marta@example.com']);
        $luis = api::add_adult($family, ['firstname' => 'Luis', 'lastname' => 'Gil', 'email' => 'luis@example.com']);
        $account = $gen->create_user(['email' => 'old@example.com', 'alternatename' => '']);
        $byaccount = api::add_adult($family, ['firstname' => 'Ana', 'lastname' => 'Gil', 'userid' => $account->id]);
        mailbad::mark('old@example.com', ['event' => 'blocked', 'reason' => '554', 'time' => 1764800000]);
        $DB->set_field('user', 'email', 'new@example.com', ['id' => $account->id]);
        $nobody = api::add_adult($family, ['firstname' => 'Eva', 'lastname' => 'Gil']);

        $asked = [];
        $bad = ['marta@example.com' => ['event' => 'bounce', 'reason' => 'Mailbox full', 'time' => 1764900000]];
        $lookup = function (string $email) use (&$asked, $bad): ?array {
            $asked[] = $email;
            return $bad[$email] ?? null;
        };
        $this->assertSame(['marked' => 2, 'cleared' => 1], mailbad::sweep($lookup));
        sort($asked);
        $this->assertSame(['luis@example.com', 'marta@example.com', 'new@example.com'], $asked);
        $this->assertSame('marta@example.com', $DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $marta]));
        $this->assertSame('marta@example.com', $DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $twin]));
        $this->assertNull($DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $luis]));
        $this->assertNull($DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $byaccount]));
        $this->assertNull($DB->get_field('local_oksigeniafamily_adult', 'mailbad', ['id' => $nobody]));

        // Nothing has changed: nothing to write.
        $this->assertSame(['marked' => 0, 'cleared' => 0], mailbad::sweep($lookup));

        // Without Marandu and with no lookup given, the round does nothing.
        if (!mailbad::available()) {
            $this->assertSame(['marked' => 0, 'cleared' => 0], mailbad::sweep());
        }
    }

    /**
     * The words of the page: a full mailbox told apart from an address that does not exist.
     */
    public function test_line(): void {
        $this->resetAfterTest();

        $this->assertSame('full', mailbad::what('bounce', '552 5.2.2 The recipient\'s mailbox is full'));
        $this->assertSame('full', mailbad::what('bounce', 'Mailbox full'));
        $this->assertSame('bounce', mailbad::what('bounce', '550 5.1.1 User unknown'));
        $this->assertSame('blocked', mailbad::what('blocked', ''));
        $this->assertSame('spam', mailbad::what('spam', ''));

        $this->assertSame('', mailbad::line((object) ['mailbad' => null]));
        $line = mailbad::line((object) ['mailbad' => 'marta@example.com', 'mailbadevent' => 'bounce',
            'mailbadwhy' => 'Mailbox full', 'mailbadtime' => 1764900000]);
        $this->assertStringContainsString(get_string('mailbad:full', 'local_oksigeniafamily'), $line);
    }

    /**
     * The list shows the need only while somebody has it, finds the family and says whose mail it is; «Your work» takes
     * whoever runs the families to it; the household says it, with the adult's own key.
     */
    public function test_list_work_and_household(): void {
        $this->resetAfterTest();
        $now = time();

        $family = api::create_family();
        $marta = api::add_adult($family, ['firstname' => 'Marta', 'lastname' => 'Gil', 'email' => 'marta@example.com',
            'sourcekey' => 'eguahe:a12']);
        api::add_adult(api::create_family(), ['firstname' => 'Luis', 'lastname' => 'Rey', 'email' => 'luis@example.com']);
        $this->assertNotContains('mail', families::needs());

        mailbad::mark('marta@example.com', ['event' => 'bounce', 'reason' => '550', 'time' => $now]);
        $this->assertContains('mail', families::needs());
        $this->assertSame(1, families::need_counts($now)['mail']);
        $found = families::search('', 'active', 0, 'mail', $now);
        $this->assertSame([$family], array_map(fn($one) => (int) $one->id, $found['families']));
        $flags = families::flags($found['families'], $found['people'], 'mail', $now);
        $texts = array_column($flags[$family], 'flagtext');
        $this->assertContains(get_string('flag:mail', 'local_oksigeniafamily', 'Marta Gil'), $texts);

        $doors = work::for_user((int) get_admin()->id, $now);
        $alerts = array_column($doors[0]['alerts'], 'text');
        $this->assertContains(get_string('work:alert:mail:one', 'local_oksigeniafamily'), $alerts);

        $adult = api::household($family, true)->adults[0];
        $this->assertSame($marta, $adult->adultid);
        $this->assertSame('eguahe:a12', $adult->sourcekey);
        $this->assertTrue($adult->mailbad);
    }
}
