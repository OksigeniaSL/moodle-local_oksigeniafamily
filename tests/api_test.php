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

namespace local_oksigeniafamily;

/**
 * Tests for the API that other plugins use.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_oksigeniafamily\api
 */
#[\PHPUnit\Framework\Attributes\CoversClass(api::class)]
final class api_test extends \advanced_testcase {
    /**
     * A family with an adult (with an account and a phone) and two children: who is family of whom, by account, by
     * adult and by phone; a child's key in the school's data; and a child who leaves.
     */
    public function test_records(): void {
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $parent = $generator->create_user();
        $ana = $generator->create_user();
        $leo = $generator->create_user();

        $familyid = api::create_family('csv', 'household:7');
        $adultid = api::add_adult($familyid, [
            'firstname' => 'Pilar', 'lastname' => 'Gil', 'phone' => '+34600000001', 'phoneverified' => true, 'userid' => $parent->id,
        ]);
        $anaid = api::add_child($familyid, (int) $ana->id, 'cifra:11');
        $leoid = api::add_child($familyid, (int) $leo->id);
        // Adding the same student again keeps their record.
        $this->assertSame($anaid, api::add_child($familyid, (int) $ana->id));
        // A child of Infantil, with no account yet, only by their key.
        api::add_child($familyid, null, 'cifra:12');

        $this->assertEqualsCanonicalizing([(int) $ana->id, (int) $leo->id], api::children_of_user((int) $parent->id));
        $this->assertTrue(api::is_guardian((int) $parent->id, (int) $ana->id));
        $this->assertFalse(api::is_guardian((int) $ana->id, (int) $leo->id));
        $this->assertTrue(api::adult_has_child($adultid, (int) $leo->id));
        $this->assertCount(3, api::children_of_adult($adultid));
        $this->assertSame([$adultid], array_map('intval', array_keys(api::adults_of_child((int) $ana->id))));
        $this->assertSame($adultid, (int) api::adult_by_phone('+34600000001')->id);
        $this->assertNull(api::adult_by_phone('+34600000009'));
        $this->assertSame('cifra:11', api::child_source_key((int) $ana->id, 'cifra'));
        $this->assertNull(api::child_source_key((int) $ana->id, 'oneroster'));

        $sink = $this->redirectEvents();
        api::unlink_child($leoid, 'manual');
        $events = array_filter($sink->get_events(), fn($event) => $event instanceof event\child_unlinked);
        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertSame((int) $leo->id, (int) $event->relateduserid);
        $this->assertSame('manual', $event->other['reason']);
        $this->assertNull($event->other['adultid']);
        $this->assertSame([(int) $ana->id], api::children_of_user((int) $parent->id));
        $this->assertFalse(api::adult_has_child($adultid, (int) $leo->id));
    }

    /**
     * Claiming a student's code: a new adult starts a family of their own, the same adult again (by a phone someone vouches
     * for) stays in it, another adult starts another; the student's other adults are told; a wrong, revoked or expired code
     * fails.
     */
    public function test_claim(): void {
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $mother = $generator->create_user();
        $code = api::issue_claim_code((int) $ana->id);
        $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{8}$/', $code);

        // The mother, with an account, claims it first; then the father, with only a phone, typed in lower case.
        $first = api::claim($code, ['firstname' => 'Marta', 'userid' => $mother->id]);
        $this->assertSame((int) $ana->id, $first->childuserid);
        $this->assertTrue(api::is_guardian((int) $mother->id, (int) $ana->id));

        $messages = $this->redirectMessages();
        $typed = strtolower(substr($code, 0, 4) . '-' . substr($code, 4));
        $second = api::claim($typed, ['firstname' => 'Juan', 'phone' => '+34600000002']);
        $this->assertNotEquals($first->familyid, $second->familyid);
        $this->assertCount(2, api::adults_of_child((int) $ana->id));
        // The mother hears of the new adult.
        $this->assertContains((int) $mother->id, array_map('intval', array_column($messages->get_messages(), 'useridto')));

        // The father by his phone, which WhatsApp vouches for, twice: the second time he is the same adult, in the same family.
        $vouched = api::claim($code, ['phone' => '+34600000002'], true);
        $this->assertNotSame((int) $second->id, (int) $vouched->id);
        $again = api::claim($code, ['phone' => '+34600000002'], true);
        $this->assertSame((int) $vouched->id, (int) $again->id);

        foreach (['WRONGCOD', ''] as $wrong) {
            try {
                api::claim($wrong, ['phone' => '+34600000003']);
                $this->fail('A wrong code must not join anyone.');
            } catch (\moodle_exception $e) {
                $this->assertSame('claiminvalid', $e->errorcode);
            }
        }
        // The student, signed in, cannot join their own family as an adult.
        try {
            api::claim($code, ['firstname' => 'Ana', 'userid' => (int) $ana->id]);
            $this->fail('A student must not claim their own code.');
        } catch (\moodle_exception $e) {
            $this->assertSame('claimself', $e->errorcode);
        }
        api::revoke_claim_codes((int) $ana->id);
        $this->expectException(\moodle_exception::class);
        api::claim($code, ['phone' => '+34600000004']);
    }

    /**
     * A number typed first by someone else does not catch its owner: when WhatsApp vouches for it later, they get their own
     * record, and only theirs answers to that number.
     */
    public function test_a_typed_number_does_not_catch_its_owner(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $number = '+14155550142';
        $hers = $generator->create_user();
        $his = $generator->create_user();

        $impostor = api::claim(api::issue_claim_code((int) $his->id), ['firstname' => 'Someone', 'phone' => $number]);
        $this->assertNull(api::adult_by_phone($number));
        $this->assertSame([], api::adults_by_phone($number));

        $owner = api::claim(api::issue_claim_code((int) $hers->id), ['firstname' => 'Owner', 'phone' => $number], true);
        $this->assertNotSame((int) $impostor->id, (int) $owner->id);
        $this->assertNotSame((int) $impostor->familyid, (int) $owner->familyid);
        $this->assertSame((int) $owner->id, (int) api::adult_by_phone($number)->id);
        $this->assertSame([(int) $hers->id], array_values(array_map(
            fn($child) => (int) $child->userid,
            api::children_of_adult((int) $owner->id)
        )));
        $this->assertSame(0, (int) $impostor->phoneverified);
    }

    /**
     * A caller who already knows the adult says so: a second child joins the same record, and one who has left starts anew.
     */
    public function test_claim_by_a_known_adult(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $first = api::claim(api::issue_claim_code((int) $generator->create_user()->id), ['firstname' => 'Ana']);

        $second = api::claim(
            api::issue_claim_code((int) $generator->create_user()->id),
            ['firstname' => 'Ana', 'adultid' => (int) $first->id]
        );
        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertCount(2, api::children_of_adult((int) $first->id));

        api::remove_adult((int) $first->id);
        $third = api::claim(
            api::issue_claim_code((int) $generator->create_user()->id),
            ['firstname' => 'Ana', 'adultid' => (int) $first->id]
        );
        $this->assertNotSame((int) $first->id, (int) $third->id);
    }

    /**
     * A number stops counting as theirs when it changes, unless whoever changes it vouches for the new one.
     */
    public function test_a_changed_number_is_not_vouched_for(): void {
        $this->resetAfterTest();
        $familyid = api::create_family();
        $adultid = api::add_adult($familyid, ['firstname' => 'Ana', 'phone' => '+14155550143', 'phoneverified' => true]);
        $this->assertSame($adultid, (int) api::adult_by_phone('+14155550143')->id);

        api::update_adult($adultid, ['firstname' => 'Ana María']);
        $this->assertSame($adultid, (int) api::adult_by_phone('+14155550143')->id);

        api::update_adult($adultid, ['phone' => '+14155550144']);
        $this->assertNull(api::adult_by_phone('+14155550144'));

        api::update_adult($adultid, ['phone' => '+14155550145', 'phoneverified' => true]);
        $this->assertSame($adultid, (int) api::adult_by_phone('+14155550145')->id);

        // A number the adult typed is not vouched for by a change of something else (a name, an e-mail from an import),
        // even when the caller says it vouches: only with the number itself.
        $typed = api::add_adult($familyid, ['firstname' => 'Luis', 'phone' => '+14155550146']);
        api::update_adult($typed, ['firstname' => 'Luis Miguel', 'phoneverified' => true]);
        api::update_adult($typed, ['email' => 'luis@example.com']);
        $this->assertNull(api::adult_by_phone('+14155550146'));
        // The school marks it, with the number: then it counts. And it can say it does not.
        api::update_adult($typed, ['phone' => '+14155550146', 'phoneverified' => true]);
        $this->assertSame($typed, (int) api::adult_by_phone('+14155550146')->id);
        api::update_adult($typed, ['phone' => '+14155550146', 'phoneverified' => false]);
        $this->assertNull(api::adult_by_phone('+14155550146'));
    }

    /**
     * A phone that was only typed proves nothing. With a valid code and another parent's number, nobody gets into that
     * parent's family: a new adult in a new family keeps the number, and that parent stays exactly as they were. Only
     * when someone vouches for the number does it join them. An account still joins by itself, and keeps the phone it
     * gives.
     */
    public function test_claim_by_phone_only_when_verified(): void {
        global $DB;
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $own = $generator->create_user();
        $stranger = $generator->create_user();
        $number = '+14155550101';
        $familyid = api::create_family('csv', 'F1');
        $parent = api::add_adult($familyid, ['firstname' => 'Marta', 'lastname' => 'Gil', 'phone' => $number, 'phoneverified' => true]);
        api::add_child($familyid, (int) $own->id);
        $before = $DB->get_record('local_oksigeniafamily_adult', ['id' => $parent]);

        // Somebody holding the code of another student types Marta's number.
        $code = api::issue_claim_code((int) $stranger->id);
        $sink = $this->redirectEvents();
        $joined = api::claim($code, ['firstname' => 'Someone', 'phone' => $number]);
        $updates = array_filter($sink->get_events(), fn($event) => $event instanceof event\adult_updated);
        $sink->close();

        $this->assertNotSame($parent, (int) $joined->id);
        $this->assertNotSame($familyid, (int) $joined->familyid);
        $this->assertSame($number, $joined->phone);
        $this->assertSame([], $updates);
        $this->assertEquals($before, $DB->get_record('local_oksigeniafamily_adult', ['id' => $parent]));
        $this->assertFalse(api::adult_has_child($parent, (int) $stranger->id));
        $this->assertSame([(int) $own->id], array_map(
            fn($child) => (int) $child->userid,
            array_values(api::children_of_adult($parent))
        ));
        $this->assertSame(1, $DB->count_records('local_oksigeniafamily_child', ['familyid' => $familyid]));

        // Saying nothing is the same as saying it is not verified, whatever the code.
        $other = api::claim(api::issue_claim_code((int) $own->id), ['phone' => $number]);
        $this->assertNotSame($parent, (int) $other->id);
        $this->assertNotSame($familyid, (int) $other->familyid);

        // With the number vouched for, it is Marta: she gets the student, in her family.
        $verified = api::claim($code, ['phone' => $number], true);
        $this->assertSame($parent, (int) $verified->id);
        $this->assertSame($familyid, (int) $verified->familyid);
        $this->assertTrue(api::adult_has_child($parent, (int) $stranger->id));

        // A new number, vouched for or not, is a new adult.
        $fresh = api::claim($code, ['phone' => '+14155550109'], true);
        $this->assertNotSame($parent, (int) $fresh->id);

        // An account joins by itself, and it is its own phone that it changes.
        $mother = $generator->create_user();
        $withaccount = api::add_adult(api::create_family(), ['firstname' => 'Ana', 'userid' => $mother->id]);
        $signedin = api::claim($code, ['firstname' => 'Ana', 'userid' => $mother->id, 'phone' => '+14155550108']);
        $this->assertSame($withaccount, (int) $signedin->id);
        $this->assertSame('+14155550108', $signedin->phone);
        $this->assertSame($number, $DB->get_field('local_oksigeniafamily_adult', 'phone', ['id' => $parent]));
    }

    /**
     * Those who manage the families get the notice with a link to the record, where they can remove the adult; the
     * student's other adults, with «Not of my family», to take the newcomer out themselves.
     */
    public function test_claim_notice_links_to_the_record(): void {
        global $DB;
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $mother = $generator->create_user();
        $manager = $generator->create_user();
        // Whoever runs the families: since 0.3.36 no role has it by itself.
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        assign_capability('local/oksigeniafamily:manage', CAP_ALLOW, $managerrole, \context_system::instance()->id, true);
        assign_capability('local/oksigeniafamily:requestconsent', CAP_ALLOW, $managerrole, \context_system::instance()->id, true);
        $generator->role_assign($managerrole, $manager->id);
        $code = api::issue_claim_code((int) $ana->id);
        api::claim($code, ['firstname' => 'Marta', 'userid' => $mother->id]);

        $sink = $this->redirectMessages();
        $joined = api::claim($code, ['firstname' => 'Juan', 'phone' => '+14155550102']);
        $messages = [];
        foreach ($sink->get_messages() as $message) {
            $messages[(int) $message->useridto] = $message;
        }
        $this->assertStringContainsString('family.php?id=' . $joined->familyid, $messages[$manager->id]->contexturl);
        $this->assertStringContainsString('notyours.php?a=', $messages[$mother->id]->contexturl);
    }

    /**
     * Every adult with a number, and a change of details that says which phone the adult had.
     */
    public function test_phone_and_updates(): void {
        $this->resetAfterTest();

        $vouched = ['firstname' => 'Pilar', 'phone' => '+34600000001', 'phoneverified' => true];
        $first = api::add_adult(api::create_family(), $vouched);
        $second = api::add_adult(api::create_family(), $vouched);
        $this->assertEqualsCanonicalizing([$first, $second], array_map('intval', array_keys(api::adults_by_phone('+34600000001'))));

        $sink = $this->redirectEvents();
        $this->assertFalse(api::update_adult($first, ['phone' => '+34600000001']));
        $this->assertTrue(api::update_adult($first, [
            'phone' => '+34600000009',
            'phoneverified' => true,
            'email' => 'pilar@example.com',
        ]));
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof event\adult_updated));
        $this->assertCount(1, $events);
        // The number itself does not go to the log: its hash does.
        $this->assertSame(hash('sha256', '+34600000001'), $events[0]->other['oldphonehash']);
        $this->assertArrayNotHasKey('oldphone', $events[0]->other);
        $this->assertSame([$second], array_map('intval', array_keys(api::adults_by_phone('+34600000001'))));
        $this->assertSame($first, (int) api::adult_by_phone('+34600000009')->id);
    }

    /**
     * A family started by another plugin, as the admissions team does at enrolment: found again by its household's key,
     * its adults by e-mail (in their record or in their account, in any case), and a child known only by that plugin's
     * key who gains their account later, in the same record.
     */
    public function test_family_from_another_plugin(): void {
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $familyid = api::create_family('eguahe', 'eguahe:12');
        $marta = api::add_adult($familyid, ['firstname' => 'Marta', 'email' => 'Marta.Gil@example.com', 'phone' => '+34600000002']);
        $father = $generator->create_user(['email' => 'luis.gil@example.com']);
        $luis = api::add_adult($familyid, ['firstname' => 'Luis', 'userid' => $father->id]);
        $childid = api::add_child($familyid, null, 'eguahe:30');

        $this->assertSame($familyid, api::family_by_key('eguahe', 'eguahe:12'));
        $this->assertNull(api::family_by_key('csv', 'eguahe:12'));
        $this->assertSame([$marta], array_map('intval', array_keys(api::adults_by_email(' marta.gil@EXAMPLE.com'))));
        $this->assertSame([$luis], array_map('intval', array_keys(api::adults_by_email('Luis.Gil@example.com'))));
        $this->assertSame([], api::adults_by_email(''));
        // A phone typed in a form is not vouched for.
        $this->assertSame([], api::adults_by_phone('+34600000002'));

        // The student's account arrives: the same child gains it.
        $student = $generator->create_user();
        $this->assertSame($childid, api::add_child($familyid, (int) $student->id, 'eguahe:30'));
        $this->assertSame([(int) $student->id], api::children_of_user((int) $father->id));

        // An adult who left, and a closed family, are no longer found.
        api::remove_adult($luis);
        $this->assertSame([], api::adults_by_email('luis.gil@example.com'));
        api::unlink_child($childid, 'manual');
        api::close_family($familyid);
        $this->assertNull(api::family_by_key('eguahe', 'eguahe:12'));
        $this->assertSame([], api::adults_by_email('marta.gil@example.com'));
    }

    /**
     * Who an adult is, for Oksigenia Marandu's list of numbers.
     */
    public function test_marandu_label(): void {
        global $CFG;
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/local/oksigeniafamily/lib.php');

        $ana = $this->getDataGenerator()->create_user(['firstname' => 'Ana']);
        $familyid = api::create_family();
        $adultid = api::add_adult($familyid, ['firstname' => 'Lucía', 'lastname' => 'Sanz', 'phone' => '+34600000001']);
        api::add_child($familyid, (int) $ana->id);

        $this->assertSame('Lucía Sanz (family of Ana)', local_oksigeniafamily_oksigeniamarandu_label($adultid));
        $this->assertNull(local_oksigeniafamily_oksigeniamarandu_label($adultid + 100));
    }

    /**
     * The roll of households: each with its children and adults, names and e-mail from the account when the record has
     * none, a child known only by a key without a name, and the gone and the closed only when asked for.
     */
    public function test_households(): void {
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $parent = $generator->create_user(['firstname' => 'Marta', 'lastname' => 'Rey', 'email' => 'marta@example.com']);
        $lucia = $generator->create_user(['firstname' => 'Lucía', 'lastname' => 'Rey']);
        $hugo = $generator->create_user();

        $familyid = api::create_family('cifra', 'H-7');
        $martaid = api::add_adult($familyid, ['userid' => $parent->id]);
        $pabloid = api::add_adult($familyid, [
            'firstname' => 'Pablo', 'lastname' => 'Gil', 'email' => 'pablo@example.com',
            'phone' => '+34600000001', 'phoneverified' => true,
        ]);
        $luciaid = api::add_child($familyid, (int) $lucia->id, 'cifra:11');
        $keyonlyid = api::add_child($familyid, null, 'cifra:12');
        $hugoid = api::add_child($familyid, (int) $hugo->id);
        api::unlink_child($hugoid, 'manual');

        $closedid = api::create_family();
        api::add_adult($closedid, ['firstname' => 'Eva']);
        api::close_family($closedid);

        $households = api::households();
        $this->assertSame([$familyid], array_keys($households));
        $home = $households[$familyid];
        $this->assertSame('cifra', $home->source);
        $this->assertSame('H-7', $home->sourcekey);
        $this->assertSame([$luciaid, $keyonlyid], array_column($home->children, 'childid'));
        $this->assertSame('Lucía', $home->children[0]->firstname);
        $this->assertSame('cifra:11', $home->children[0]->sourcekey);
        $this->assertNull($home->children[1]->userid);
        $this->assertNull($home->children[1]->firstname);

        [$marta, $pablo] = $home->adults;
        $this->assertSame([$martaid, $pabloid], [$marta->adultid, $pablo->adultid]);
        $this->assertSame(
            ['Marta', 'Rey', 'marta@example.com', null, false],
            [$marta->firstname, $marta->lastname, $marta->email, $marta->phone, $marta->phoneverified]
        );
        $this->assertSame(
            ['Pablo', 'pablo@example.com', '+34600000001', true],
            [$pablo->firstname, $pablo->email, $pablo->phone, $pablo->phoneverified]
        );

        // Everyone, the gone child and the closed household included, with when.
        $all = api::households(false);
        $this->assertSame([$familyid, $closedid], array_keys($all));
        $gone = array_values(array_filter($all[$familyid]->children, fn($c) => $c->childid === $hugoid))[0];
        $this->assertSame(api::LEFT, $gone->status);
        $this->assertNotNull($gone->timeleft);
        $this->assertSame(api::CLOSED, $all[$closedid]->status);
        $this->assertNotNull($all[$closedid]->timeclosed);
    }

    /**
     * The school's data names and places the students of a key: a student without an account gets the name, one with an
     * account keeps the account's name, both get the group, every record of the key changes (a child of two homes), and
     * the same values again change nothing.
     */
    public function test_child_details_from_the_school(): void {
        $this->resetAfterTest();

        $lucia = $this->getDataGenerator()->create_user(['firstname' => 'Lucía', 'lastname' => 'Rey']);
        $first = api::create_family();
        $second = api::create_family();
        api::add_child($first, null, 'cifra:21');
        api::add_child($second, null, 'cifra:21');
        api::add_child($first, (int) $lucia->id, 'cifra:22');

        $this->assertSame(2, api::set_child_details('cifra:21', ' Hugo ', 'Gil', 'INF 3ºA'));
        $this->assertSame(1, api::set_child_details('cifra:22', 'Otra', 'Persona', 'PRI 2ºB'));
        $this->assertSame(0, api::set_child_details('cifra:21', 'Hugo', 'Gil', 'INF 3ºA'));
        $this->assertSame(0, api::set_child_details('cifra:99', 'Nadie', null, null));

        $households = api::households();
        foreach ([$first, $second] as $familyid) {
            $hugo = $households[$familyid]->children[0];
            $this->assertSame(['Hugo', 'Gil', 'INF 3ºA'], [$hugo->firstname, $hugo->lastname, $hugo->group]);
        }
        $withaccount = $households[$first]->children[1];
        $this->assertSame(['Lucía', 'Rey', 'PRI 2ºB'], [$withaccount->firstname, $withaccount->lastname, $withaccount->group]);

        // An empty group clears it.
        $this->assertSame(2, api::set_child_details('cifra:21', 'Hugo', 'Gil', ''));
        $this->assertNull(api::households()[$first]->children[0]->group);

        // The day of birth, when given; leaving it out keeps it.
        $born = gmmktime(12, 0, 0, 5, 14, 2010);
        $this->assertSame(2, api::set_child_details('cifra:21', 'Hugo', 'Gil', '', $born));
        $this->assertSame(0, api::set_child_details('cifra:21', 'Hugo', 'Gil', ''));
        $this->assertSame($born, api::households()[$first]->children[0]->birthdate);
        $this->assertSame(0, api::households()[$first]->children[1]->birthdate);
    }

    /**
     * From a person to their open families, as an adult, with where each came from; not where they are only a child, nor
     * a closed one.
     */
    public function test_families_of_user(): void {
        $this->resetAfterTest();

        $parent = $this->getDataGenerator()->create_user();
        $first = api::create_family('eguahe', 'eguahe:12');
        $second = api::create_family();
        $closed = api::create_family();
        $theirs = api::create_family();
        foreach ([$first, $second, $closed] as $familyid) {
            api::add_adult($familyid, ['userid' => (int) $parent->id]);
            api::add_child($familyid, null, "cifra:$familyid");
        }
        api::close_family($closed);
        api::add_adult($theirs, ['firstname' => 'Otra']);
        api::add_child($theirs, (int) $parent->id);

        $families = api::families_of_user((int) $parent->id);
        $this->assertSame([$first, $second], array_keys($families));
        $this->assertSame('eguahe', $families[$first]->source);
        $this->assertSame('eguahe:12', $families[$first]->sourcekey);
        $this->assertSame([], api::families_of_user((int) $this->getDataGenerator()->create_user()->id));
    }

    /**
     * From a family to the accounts of its active adults: not those without an account, nor a suspended one, nor any
     * once the family is closed.
     */
    public function test_adult_users_of_family(): void {
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $mother = $generator->create_user();
        $father = $generator->create_user(['suspended' => 1]);
        $familyid = api::create_family();
        api::add_adult($familyid, ['userid' => (int) $mother->id]);
        api::add_adult($familyid, ['userid' => (int) $father->id]);
        api::add_adult($familyid, ['firstname' => 'Abuela', 'phone' => '+34600000077']);
        api::add_child($familyid, null, 'cifra:77');

        $this->assertSame([(int) $mother->id], api::adult_users_of_family($familyid));
        api::close_family($familyid);
        $this->assertSame([], api::adult_users_of_family($familyid));
    }

    /**
     * The roll one household at a time, in small batches, is the same as all at once; and without adults when only the
     * children are wanted.
     */
    public function test_each_household_in_batches(): void {
        $this->resetAfterTest();

        $ids = [];
        for ($i = 1; $i <= 7; $i++) {
            $familyid = api::create_family();
            api::add_adult($familyid, ['firstname' => "Adulto $i"]);
            api::add_child($familyid, null, "cifra:$i");
            $ids[] = $familyid;
        }
        api::close_family($ids[2]);

        $batched = iterator_to_array(api::each_household(true, true, 3));
        $this->assertEquals(api::households(), $batched);
        $this->assertCount(6, $batched);
        $this->assertArrayNotHasKey($ids[2], $batched);

        $all = iterator_to_array(api::each_household(false, true, 2));
        $this->assertCount(7, $all);

        foreach (api::each_household(true, false, 4) as $familyid => $household) {
            $this->assertSame([], $household->adults);
            $this->assertCount(1, $household->children);
            $this->assertSame($familyid, $household->familyid);
        }
    }

    /**
     * One household, the same as in the whole roll: without adults unless asked, and none for a closed family or one that
     * is not there, unless the gone are wanted too.
     */
    public function test_household(): void {
        $this->resetAfterTest();

        $familyid = api::create_family();
        api::add_adult($familyid, ['firstname' => 'Marta', 'phone' => '+34600000001']);
        api::add_child($familyid, null, 'cifra:41');
        api::set_child_details('cifra:41', 'Lucía', 'Pérez', 'INF 3ºA');
        $other = api::create_family();
        api::add_child($other, null, 'cifra:42');

        $one = api::household($familyid);
        $this->assertSame([], $one->adults);
        $lucia = $one->children[0];
        $this->assertSame(['Lucía', 'Pérez', 'INF 3ºA'], [$lucia->firstname, $lucia->lastname, $lucia->group]);
        // The stage, guessed from the group's name; none without a group.
        $this->assertSame('INF', $lucia->stage);
        $this->assertSame('', api::household($other)->children[0]->stage);
        $this->assertEquals(api::households()[$familyid], api::household($familyid, true));
        $this->assertSame('Marta', api::household($familyid, true)->adults[0]->firstname);

        api::close_family($other);
        $this->assertNull(api::household($other));
        $this->assertSame($other, api::household($other, false, false)->familyid);
        $this->assertNull(api::household($other + 1000));
    }

    /**
     * A phone as a hint for the staff: whoever has it in their record, vouched for or typed, the vouched for first; never
     * one who left or a closed household, and nothing for a number without its country code.
     */
    public function test_adults_by_phone_hint(): void {
        $this->resetAfterTest();
        $number = '+34600000077';

        $typedfamily = api::create_family();
        $typed = api::add_adult($typedfamily, ['firstname' => 'Typed', 'phone' => $number]);
        $schoolfamily = api::create_family('cifra', 'H-77');
        $school = api::add_adult(
            $schoolfamily,
            ['firstname' => 'School', 'phone' => $number, 'phoneverified' => true, 'quiet' => true]
        );
        $gone = api::add_adult($schoolfamily, ['firstname' => 'Gone', 'phone' => $number, 'phoneverified' => true]);
        api::remove_adult($gone);
        $closed = api::create_family();
        api::add_adult($closed, ['firstname' => 'Closed', 'phone' => $number, 'phoneverified' => true]);
        api::close_family($closed);

        $found = api::adults_by_phone_hint($number);
        $this->assertSame([$school, $typed], array_map('intval', array_keys($found)));
        $this->assertSame(['1', '0'], array_map(fn($adult) => (string) $adult->phoneverified, array_values($found)));
        $this->assertSame(
            [$schoolfamily, $typedfamily],
            array_map(fn($adult) => (int) $adult->familyid, array_values($found))
        );
        $this->assertSame('1', (string) $found[$school]->quiet);
        // Only the one vouched for answers to who is writing.
        $this->assertSame([$school], array_map('intval', array_keys(api::adults_by_phone($number))));

        // Written as people write it, and from abroad with 00.
        $this->assertSame(array_keys($found), array_keys(api::adults_by_phone_hint('+34 600 00 00 77')));
        $this->assertSame(array_keys($found), array_keys(api::adults_by_phone_hint('0034600000077')));
        $this->assertSame([], api::adults_by_phone_hint('600000077'));
        $this->assertSame([], api::adults_by_phone_hint(''));
        $this->assertSame([], api::adults_by_phone_hint('+34600000078'));
    }

    /**
     * Moodle's parent role follows the records: given to each adult with an account over each child, taken away when
     * the child leaves, and none at all while the site chooses no role.
     */
    public function test_parent_role(): void {
        global $DB;
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $parent = $generator->create_user();
        $ana = $generator->create_user();
        $roleid = create_role('Parent', 'familyparent', '');
        set_role_contextlevels($roleid, [CONTEXT_USER]);
        $context = \context_user::instance((int) $ana->id);

        $familyid = api::create_family();
        api::add_adult($familyid, ['userid' => $parent->id]);
        $childid = api::add_child($familyid, (int) $ana->id);
        $this->assertFalse(user_has_role_assignment((int) $parent->id, $roleid, $context->id));

        set_config('parentroleid', $roleid, 'local_oksigeniafamily');
        local\roles::sync_all();
        $this->assertTrue(user_has_role_assignment((int) $parent->id, $roleid, $context->id));
        $this->assertTrue($DB->record_exists('role_assignments', ['component' => 'local_oksigeniafamily', 'itemid' => $familyid]));

        // A student who claimed a classmate's code (an adult of that family who is a child in their own) is no parent.
        $leo = $generator->create_user();
        $leofamily = api::create_family();
        api::add_adult($leofamily, ['firstname' => 'Marta']);
        api::add_child($leofamily, (int) $leo->id);
        api::add_adult($familyid, ['userid' => $leo->id]);
        local\roles::sync_family($familyid);
        $this->assertFalse(user_has_role_assignment((int) $leo->id, $roleid, $context->id));
        $this->assertTrue(user_has_role_assignment((int) $parent->id, $roleid, $context->id));

        api::unlink_child($childid, 'manual');
        $this->assertFalse(user_has_role_assignment((int) $parent->id, $roleid, $context->id));
    }

    /**
     * An adult a person takes out of a family cannot come back with what the pages showed them: the family's invitation
     * and its children's own page codes stop, and the pages make new ones; a letter's code stays, for the school to
     * withdraw. Taken out by the school's data, only the invitation stops. A child a person takes out of a family loses
     * their page code, and the family its invitation.
     */
    public function test_removing_stops_shown_codes(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_oksigeniafamily');
        $gen = $this->getDataGenerator();
        $leo = $gen->create_user();
        $parent = $gen->create_user();
        $letter = api::issue_claim_code((int) $leo->id);
        $eva = api::claim($letter, ['userid' => (int) $parent->id, 'firstname' => 'Eva']);
        $familyid = (int) $eva->familyid;
        $page = api::join_for_student((int) $leo->id)['code'];
        $invite = api::invite_for_family($familyid)['code'];

        api::remove_adult(api::add_adult($familyid, ['firstname' => 'Luis']), 'import');
        $this->assertNull(api::code_student($invite));
        $this->assertSame((int) $leo->id, api::code_student($page));

        $invite = api::invite_for_family($familyid)['code'];
        api::remove_adult(api::add_adult($familyid, ['firstname' => 'Rosa']));
        $this->assertNull(api::code_student($invite));
        $this->assertNull(api::code_student($page));
        $this->assertSame((int) $leo->id, api::code_student($letter));
        // The pages make new ones.
        $page = api::join_for_student((int) $leo->id)['code'];
        $invite = api::invite_for_family($familyid)['code'];
        $this->assertSame((int) $leo->id, api::code_student($page));
        $this->assertSame((int) $leo->id, api::code_student($invite));

        api::add_child($familyid, (int) $gen->create_user()->id);
        api::unlink_child((int) $eva->childid, 'manual');
        $this->assertNull(api::code_student($page));
        $this->assertNull(api::code_student($invite));
        $this->assertSame((int) $leo->id, api::code_student($letter));
    }

    /**
     * The claim page sent again (a reload) is the same adult, not another one, and nobody is told twice; another name with
     * the same number is somebody else. An invitation whose child has left the family gives one who is still in it.
     */
    public function test_reload_is_the_same_adult(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_oksigeniafamily');
        $gen = $this->getDataGenerator();
        $leo = $gen->create_user();
        $mother = $gen->create_user();
        $code = api::issue_claim_code((int) $leo->id);
        api::claim($code, ['userid' => (int) $mother->id, 'firstname' => 'Marta']);
        $juan = ['firstname' => 'Juan', 'lastname' => 'Peña', 'phone' => '+34600000002'];

        $first = api::claim($code, $juan);
        $sink = $this->redirectMessages();
        $again = api::claim($code, ['firstname' => 'juan', 'lastname' => 'Pena'] + $juan);
        $this->assertSame(0, $sink->count());
        $sink->close();
        $this->assertSame((int) $first->id, (int) $again->id);
        $this->assertCount(2, api::adults_of_child((int) $leo->id));
        $other = api::claim($code, ['firstname' => 'Pedro'] + $juan);
        $this->assertNotSame((int) $first->id, (int) $other->id);

        // An invitation, twice from the same page: one adult.
        $lola = $gen->create_user();
        api::add_child((int) $first->familyid, (int) $lola->id);
        $invite = api::invite_for_family((int) $first->familyid)['code'];
        $rosa = ['firstname' => 'Rosa', 'email' => 'rosa@example.com'];
        $one = api::claim($invite, $rosa);
        $this->assertSame((int) $one->id, (int) api::claim($invite, $rosa)->id);
        $this->assertSame((int) $leo->id, $one->childuserid);

        // Leo leaves that family: the invitation gives Lola.
        $leochild = (int) $DB->get_field(
            'local_oksigeniafamily_child',
            'id',
            ['familyid' => $first->familyid, 'userid' => $leo->id]
        );
        api::unlink_child($leochild, 'import');
        $ana = api::claim($invite, ['firstname' => 'Ana']);
        $this->assertSame((int) $lola->id, $ana->childuserid);
        $this->assertSame((int) $DB->get_field(
            'local_oksigeniafamily_child',
            'id',
            ['familyid' => $first->familyid, 'userid' => $lola->id]
        ), $ana->childid);
    }

    /**
     * An account the school gives to somebody else lets go of every adult it was, who stay without an account in their
     * families, and of the parent role this plugin gave it; the other plugins hear of each adult. A student's account,
     * who stays, is left as it is.
     */
    public function test_account_reassigned(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $roleid = create_role('Parent', 'familyparent', '');
        set_role_contextlevels($roleid, [CONTEXT_USER]);
        set_config('parentroleid', $roleid, 'local_oksigeniafamily');
        $leo = $generator->create_user();
        $lola = $generator->create_user();
        $teacher = $generator->create_user();
        $eva = api::claim(api::issue_claim_code((int) $leo->id), ['userid' => (int) $teacher->id, 'firstname' => 'Eva']);
        $second = api::create_family();
        $again = api::add_adult($second, ['firstname' => 'Eva', 'userid' => (int) $teacher->id]);
        api::add_child($second, (int) $lola->id);
        $leocontext = \context_user::instance((int) $leo->id);
        $this->assertTrue(user_has_role_assignment((int) $teacher->id, $roleid, $leocontext->id));

        $sink = $this->redirectEvents();
        api::account_reassigned((int) $teacher->id);
        $updated = array_filter($sink->get_events(), fn($event) => $event instanceof event\adult_updated);
        $sink->close();

        $ids = array_values(array_map(fn($event) => (int) $event->objectid, $updated));
        $this->assertEqualsCanonicalizing([(int) $eva->id, $again], $ids);
        $this->assertSame(0, $DB->count_records('local_oksigeniafamily_adult', ['userid' => $teacher->id]));
        $this->assertSame(api::ACTIVE, $DB->get_field('local_oksigeniafamily_adult', 'status', ['id' => $eva->id]));
        $this->assertTrue(api::adult_has_child((int) $eva->id, (int) $leo->id));
        $this->assertSame([], api::families_of_user((int) $teacher->id));
        $this->assertSame([], api::children_of_user((int) $teacher->id));
        $this->assertFalse(user_has_role_assignment((int) $teacher->id, $roleid, $leocontext->id));
        $this->assertSame(0, $DB->count_records('role_assignments', [
            'userid' => $teacher->id, 'component' => 'local_oksigeniafamily',
        ]));

        // A student who stays: their account is theirs still, also as an adult somewhere.
        $classmate = api::add_adult(api::create_family(), ['firstname' => 'Leo', 'userid' => (int) $leo->id]);
        api::account_reassigned((int) $leo->id);
        $this->assertEquals($leo->id, $DB->get_field('local_oksigeniafamily_adult', 'userid', ['id' => $classmate]));
        $this->assertTrue(api::adult_has_child((int) $eva->id, (int) $leo->id));
    }

    /**
     * No role runs every family by itself on a new site: the school gives it to whoever does (the office). A course's
     * teachers still ask the families of their course for consent.
     */
    public function test_no_role_runs_every_family(): void {
        global $DB;
        $this->resetAfterTest();
        $manager = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $teacher = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $has = fn(int $roleid, string $capability) => $DB->record_exists(
            'role_capabilities',
            ['roleid' => $roleid, 'capability' => $capability, 'permission' => CAP_ALLOW]
        );

        $this->assertFalse($has($manager, 'local/oksigeniafamily:manage'));
        $this->assertFalse($has($manager, 'local/oksigeniafamily:requestconsent'));
        $this->assertTrue($has($teacher, 'local/oksigeniafamily:requestconsent'));
    }

    /**
     * A student who left can still be reached for a while, when asked: the goodbye that goes after the school's data
     * took them away. Not before the time asked for, not in a closed family, and never by default.
     */
    public function test_adults_of_child_left_since(): void {
        $this->resetAfterTest();
        $leo = $this->getDataGenerator()->create_user();
        $familyid = api::create_family('csv', 'household:31');
        $adultid = api::add_adult($familyid, ['firstname' => 'Raúl', 'lastname' => 'Díaz', 'email' => 'raul@example.com']);
        $childid = api::add_child($familyid, (int) $leo->id);
        $before = time() - 10;

        api::unlink_child($childid, 'suspended');
        $this->assertSame([], api::adults_of_child((int) $leo->id));
        $this->assertSame([$adultid], array_map('intval', array_keys(api::adults_of_child((int) $leo->id, $before))));
        $this->assertSame([], api::adults_of_child((int) $leo->id, time() + 60));

        // Back in the family: the same record, active again.
        api::add_child($familyid, (int) $leo->id);
        $this->assertSame([$adultid], array_map('intval', array_keys(api::adults_of_child((int) $leo->id, $before))));

        api::close_family($familyid);
        $this->assertSame([], api::adults_of_child((int) $leo->id, $before));
    }

    /**
     * A child known only by their key (a nursery's youngest, without an account): their adults in every open household,
     * not the quiet ones, and who may see them, the quiet ones too. Example data.
     */
    public function test_child_by_key(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $marta = $gen->create_user(['alternatename' => '']);
        $luis = $gen->create_user(['alternatename' => '']);
        $home = api::create_family();
        $mother = api::add_adult($home, ['firstname' => 'Marta', 'lastname' => 'Gil', 'userid' => $marta->id]);
        api::add_child($home, null, 'cifra:900');
        $other = api::create_family();
        $father = api::add_adult($other, ['firstname' => 'Luis', 'lastname' => 'Rey', 'userid' => $luis->id]);
        $quiet = api::add_adult($other, ['firstname' => 'Eva', 'lastname' => 'Rey', 'quiet' => 1]);
        api::add_child($other, null, 'cifra:900');
        api::add_child(api::create_family(), null, 'cifra:901');

        $adults = api::adults_of_child_key('cifra:900');
        $this->assertEqualsCanonicalizing([$mother, $father], array_keys($adults));
        $this->assertArrayNotHasKey($quiet, $adults);
        $this->assertSame([], api::adults_of_child_key(''));
        $this->assertSame([], api::adults_of_child_key('cifra:999'));

        $this->assertTrue(api::is_guardian_of_key((int) $marta->id, 'cifra:900'));
        $this->assertTrue(api::is_guardian_of_key((int) $luis->id, 'cifra:900'));
        $this->assertFalse(api::is_guardian_of_key((int) $marta->id, 'cifra:901'));
        $this->assertFalse(api::is_guardian_of_key((int) $marta->id, ''));

        // A household that closes takes its adults with it.
        api::close_family($other);
        $this->assertSame([$mother], array_keys(api::adults_of_child_key('cifra:900')));
        $this->assertFalse(api::is_guardian_of_key((int) $luis->id, 'cifra:900'));
    }
}
