<?php

declare(strict_types=1);

// Included by runtime.php, sharing its fake service and its checks.
//
// The contact: two keys that have knocked and answered, held in each home for at most an hour. Whoever sends a poke
// holds a contact for it from then on, and whoever is knocked on holds one from the moment its owner's first answer has
// left. Receiving a poke holds nothing. A contact is written down in the home, since on the command line every command
// is a process of its own, it is counted on the machine's steady clock and held to the start of the machine it was made
// in, a home holds eight of them, and when one is over nothing is left of it: it was never a partner. A poke sent with
// a card goes through the door on the card, and only the key that made the card is its contact.
//
// The record, its time, which answer fits and how it is shown are held by contact_vectors.json; here it is the runtime
// that makes, keeps and ends them. The checks follow the tests aamio-python and the Node runtime have for the same
// thing, since a home is shared.
use Aamio\Cards;
use Aamio\Codec;
use Aamio\Coded;
use Aamio\Contact;
use Aamio\McpServer;
use Aamio\Runtime;

echo "contacts\n";

(static function () use ($check, $fake, $root): void {
    $silent = static function (string $line): void {
    };
    // The fake keeps the time it was made at, and the runtime reads the machine's clock: here they are the same again.
    $fake->now = time();
    $made = 0;
    $opened = [];
    $home = static function (string $name) use ($root, &$made): string {
        $path = $root . DIRECTORY_SEPARATOR . 'contact-' . (++$made) . '-' . $name;
        mkdir($path, 0700, true);

        return $path;
    };
    // The three clocks a contact is held to, in the test's hands: the calendar clock, the steady clock and the name of
    // this start of the machine.
    $newClock = static fn (?string $boot = 'boot-1'): \stdClass => (object) ['wall' => 1797000000, 'steady' => 5000.0, 'boot' => $boot, 'passed' => 0.0];
    // And the fake service's clock with them, in whole seconds as the service counts them: what the service says an
    // address has left moves as the test's time does.
    $pass = static function (\stdClass $clock, int|float $seconds) use ($fake): void {
        $clock->wall += $seconds;
        $clock->steady += $seconds;
        $before = (int) floor($clock->passed);
        $clock->passed += $seconds;
        $fake->now += (int) floor($clock->passed) - $before;
    };
    $open = static function (string $path, \stdClass $clock) use (&$opened, $silent): Runtime {
        $runtime = new Runtime($path, 'https://fake.test', null, true, $silent);
        $runtime->contactClock = static fn (): array => [$clock->wall, $clock->steady, $clock->boot];
        $opened[] = $runtime;

        return $runtime;
    };
    $bodies = static fn (string $w): array => array_column($fake->threads[$w]['messages'] ?? [], 'body');
    $onDisk = static fn (string $path): array => json_decode((string) file_get_contents($path . DIRECTORY_SEPARATOR . 'contacts.json'), true, 512, JSON_THROW_ON_ERROR);
    $refusal = static function (callable $act): ?\Throwable {
        try {
            $act();
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    };
    $code = static fn (?\Throwable $error): ?string => $error instanceof Coded ? $error->errorCode() : ($error === null ? null : get_class($error));
    $notes = static fn (Runtime $runtime, string $state): array => array_values(array_filter($runtime->attentionTaken(), static fn (array $one): bool => ($one['state'] ?? null) === $state));
    $texts = static fn (Runtime $runtime): array => array_map(static fn (array $entry): mixed => $entry['body']['text'] ?? null, $runtime->read());
    $ids = static fn (array $contacts): array => array_column($contacts, 'id');
    $note = 'A contact invitation. An answer comes to your board inbox, which read shows, and the conversation goes on from the reply address it gives.';
    // A signed, sealed message written straight at an inbox, the way any client could write it.
    $direct = static function (Runtime $from, string $w, array $body, ?string $sealTo) {
        $text = Codec::json($body);

        return $from->client->send($w, $sealTo !== null ? $from->keys->seal($sealTo, $text) : $text, true, null);
    };

    // Two homes, a sender and a receiver, with the clocks in the test's hands, and where the poke goes.
    $pair = static function (string $place = 'open', ?string $boot = 'boot-1', bool $partners = false) use ($home, $open, $newClock, $fake): \stdClass {
        // The fake's clock goes on from the machine's for each two homes, as a new service would.
        $fake->now = time();
        $two = (object) ['clock' => $newClock($boot), 'homeSender' => $home('sender'), 'homeReceiver' => $home('receiver')];
        $two->sender = $open($two->homeSender, $two->clock);
        $two->receiver = $open($two->homeReceiver, $two->clock);
        if ($partners) {
            $two->sender->partnerAdd('receiver', $two->receiver->keys->public);
            $two->receiver->partnerAdd('sender', $two->sender->keys->public);
        }
        $two->asked = ['to' => $two->receiver->keys->hashPrefix, 'scope' => null, 'door' => null];
        if ($place === 'scope') {
            $two->receiver->scopeNew('team');
            $two->sender->scopeAdd('team', $two->receiver->scopeKey('team')['key']);
            $two->asked['scope'] = 'team';
        } elseif ($place === 'door') {
            $door = $two->receiver->scopeNew('support');
            $two->receiver->pokeDoor('support');
            $two->sender->scopeAdd('support', null, $door['address']);
            $two->asked = ['to' => null, 'scope' => null, 'door' => 'support'];
        }

        return $two;
    };
    // A poke sent and kept by the receiver: [post id, what poke send answered].
    $invited = static function (\stdClass $two, ?string $text = null): array {
        $sent = $two->sender->pokeSend($two->asked['to'], $two->asked['scope'], $two->asked['door'], null, $text);
        [$status] = $two->receiver->pokes()->readOnce(0);
        if ($status !== 200) {
            throw new \RuntimeException('the fake board answered ' . $status);
        }

        return [$sent['post']['id'], $sent];
    };
    // The same home after its process stopped and started again, on the clocks given.
    $restarted = static function (\stdClass $two, string $side, ?\stdClass $clock = null) use ($open): Runtime {
        $two->$side->close();
        $two->$side = $open($side === 'sender' ? $two->homeSender : $two->homeReceiver, $clock ?? $two->clock);

        return $two->$side;
    };

    // ------------- a poke whose address another key has here is answered, and takes nothing over (21 December 2026)
    foreach (['a stranger who named it on the board first' => false, 'a partner' => true] as $who => $isPartner) {
        $two = $pair('open');
        [$postId, $sent] = $invited($two);
        $holder = \Aamio\Keys::generate()->public;
        if ($isPartner) {
            $two->receiver->partnerAdd('friend', $holder);
        }
        $two->receiver->peers[$sent['inbox']] = $holder;
        $answer = $two->receiver->pokeAnswer($postId, 'Hi.');
        $check($answer['outcome'] === 'delivered' && in_array('Hi.', $texts($two->sender), true) && $two->receiver->peers[$sent['inbox']] === $holder
            && ($answer['binding_conflicts'] ?? null) === [['field' => 'w', 'address' => $sent['inbox'], 'claimed_by' => $two->sender->keys->public, 'bound_to' => $holder]]
            && str_contains($answer['warning'] ?? '', $isPartner ? 'your partner friend' : $holder),
            'a poke whose address belongs to ' . $who . ' is answered, its sender reads it, and the address stays where it was', json_encode($answer));
    }

    // ------------------------------------------------------- whoever knocks, and whoever answers, holds a contact
    foreach (['open', 'scope', 'door'] as $place) {
        $two = $pair($place);
        [$postId, $sent] = $invited($two);
        $prefix = $place === 'door' ? null : $two->receiver->keys->hashPrefix;
        $check(($sent['contact'] ?? null) === ['id' => $postId, 'role' => 'knocker', 'state' => 'waiting', 'hash_prefix' => $prefix, 'key' => null, 'w' => null, 'lan' => null, 'via' => [], 'card' => false, 'ends_in' => 3600]
            && !array_key_exists('contact_note', $sent) && $two->sender->contactList() === [$sent['contact']] && $two->sender->pokeList()['contacts'] === [$sent['contact']],
            'whoever sends a poke holds a contact for it, and poke list shows it: ' . $place, json_encode($sent['contact'] ?? null));
        $check($two->receiver->contactList() === [] && $two->receiver->pokeList()['contacts'] === [] && !is_file($two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json'),
            'receiving a poke, and listing it, holds nothing: ' . $place);

        $pass($two->clock, 60);
        $answer = $two->receiver->pokeAnswer($postId, 'Hi.');
        $theirs = ['id' => $postId, 'role' => 'answerer', 'state' => 'open', 'hash_prefix' => $two->sender->keys->hashPrefix, 'key' => $two->sender->keys->public, 'w' => $sent['inbox'], 'lan' => null, 'via' => [], 'card' => false, 'ends_in' => 3540];
        $check($answer['outcome'] === 'delivered' && !array_key_exists('contact_note', $answer) && !array_key_exists('warning', $answer) && !array_key_exists('binding_conflicts', $answer) && !array_key_exists('contact', $answer) && $two->receiver->contactList() === [$theirs]
            && $two->receiver->pokeList()['contacts'] === [$theirs] && $two->sender->contactList() === [array_merge($sent['contact'], ['ends_in' => 3540])],
            'whoever answers holds a contact from the answer for as long as the poke\'s inbox takes writes, and the knocker\'s ends with it: ' . $place, json_encode($two->receiver->contactList()));
        // Each was opened for the hour a thread can have: the poke's inbox with the poke, and the answer's with the answer.
        $check($fake->threads[$sent['inbox']]['expire_at'] - $fake->threads[$sent['inbox']]['created_at'] === 3600 && $fake->threads[$answer['reply_to']]['expire_at'] === $fake->now + 3600,
            'the poke and the answer each have an inbox opened for the hour: ' . $place);

        $pass($two->clock, 40);
        $read = $texts($two->sender);
        $ours = ['id' => $postId, 'role' => 'knocker', 'state' => 'open', 'hash_prefix' => $two->receiver->keys->hashPrefix, 'key' => $two->receiver->keys->public, 'w' => $answer['reply_to'], 'lan' => null, 'via' => [], 'card' => false, 'ends_in' => 3500];
        $said = $notes($two->sender, 'contact_open');
        $kept = $onDisk($two->homeSender)['contacts'][0] ?? [];
        $check($read === ['Hi.'] && $two->sender->contactList() === [$ours] && count($said) === 1 && $said[0]['channel'] === 'contact ' . $postId
            && $said[0]['what'] === 'Poke ' . $postId . ' was answered by the key with prefix ' . $two->receiver->keys->hashPrefix . '. You are in contact for 3500 more seconds, at the reply address ' . $answer['reply_to'] . '.'
            && [$kept['key'] ?? null, $kept['w'] ?? null] === [$two->receiver->keys->public, $answer['reply_to']],
            'the answer that is read opens the knocker\'s contact, which is said once and written down: ' . $place, json_encode([$read, $said]));
        // Another message from the same key that names the poke opens nothing a second time, and the hour does not begin again.
        $pass($two->clock, 100);
        $direct($two->receiver, $sent['inbox'], ['post' => $postId, 'reply_to' => $answer['reply_to'], 'text' => 'And one more thing.'], $two->sender->keys->public);
        $more = $texts($two->sender);
        $again = $notes($two->sender, 'contact_open');
        $after = $two->sender->contactList();
        $next = $restarted($two, 'sender')->contactList();
        $check($more === ['And one more thing.'] && $again === [] && $after === [array_merge($ours, ['ends_in' => 3400])] && $next === $after,
            'another message from the same key opens nothing again, and the next process holds the contact as it was opened: ' . $place, json_encode([$more, $again, $after, $next]));

        $files = [];
        foreach ([[$two->homeSender, 'knocker', $two->sender, 3600], [$two->homeReceiver, 'answerer', $two->receiver, 3540]] as [$path, $role, $runtime, $ttl]) {
            $file = $onDisk($path);
            $one = $file['contacts'][0] ?? [];
            $files[] = array_keys($file) === ['version', 'contacts'] && $file['version'] === 1 && count($file['contacts']) === 1 && array_keys($one) === Contact::CONTACT_FIELDS
                && [$one['id'], $one['role'], $one['boot'], $one['ttl']] === [$postId, $role, 'boot-1', $ttl] && $runtime->partners === [] && !is_file($path . DIRECTORY_SEPARATOR . 'partners.json');
        }
        $check($files === [true, true], 'each home writes its contact down in the fields and the order every runtime writes them, and no partner came of it: ' . $place);
    }

    // ---------------------------------------------------------------------- it ends, and nothing is left of it
    $two = $pair();
    [$postId] = $invited($two);
    $two->receiver->pokeAnswer($postId, 'Hi.');
    $pass($two->clock, 3599.5);
    $last = array_column(array_merge($two->sender->contactList(), $two->receiver->contactList()), 'ends_in');
    $pass($two->clock, 0.5);
    $check($last === [1, 1] && $two->sender->contactList() === [] && $two->receiver->contactList() === [] && $two->sender->pokeList()['contacts'] === []
        && $onDisk($two->homeSender) === ['version' => 1, 'contacts' => []] && $onDisk($two->homeReceiver) === ['version' => 1, 'contacts' => []]
        && !str_contains((string) file_get_contents($two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json'), $two->sender->keys->public),
        'a contact ends on the steady clock, and is out of the file as well, with the key and the address it held', json_encode($last));

    $two = $pair();
    [$postId] = $invited($two);
    $two->receiver->pokeAnswer($postId, 'Hi.');
    $pass($two->clock, 600);
    $again = $restarted($two, 'receiver');
    $held = array_map(static fn (array $one): array => [$one['id'], $one['role'], $one['state'], $one['ends_in']], $again->contactList());
    $reused = $again->pokeAnswer($postId, 'Hi.');
    $check($held === [[$postId, 'answerer', 'open', 3000]] && $reused['reused'] === true && array_column($again->contactList(), 'ends_in') === [3000],
        'a contact is held by the next process, and the same words again are the same answer and the same contact', json_encode($held));
    $other = $newClock('boot-2');
    $other->wall = $two->clock->wall;
    $other->steady = $two->clock->steady;
    $fresh = $restarted($two, 'receiver', $other);
    $check($fresh->contactList() === [] && $onDisk($two->homeReceiver) === ['version' => 1, 'contacts' => []], 'and never by another start of the machine, by the name the machine gives it');

    foreach ([
        'the steady clock began again' => [null, static function (\stdClass $clock): void { $clock->steady = 12.0; }],
        'the calendar clock was set two hours forward' => [null, static function (\stdClass $clock): void { $clock->wall += 7200; }],
        'the calendar clock was set two hours back' => [null, static function (\stdClass $clock): void { $clock->wall -= 7200; }],
        'a machine with no clock of its own came up again a day later' => ['boot-1', static function (\stdClass $clock): void { $clock->steady += 30; $clock->boot = 'boot-2'; }],
    ] as $what => [$boot, $change]) {
        $two = $pair('open', $boot);
        $invited($two);
        $before = count($two->sender->contactList());
        $pass($two->clock, 30);
        $change($two->clock);
        $check($before === 1 && $restarted($two, 'sender')->contactList() === [], 'clocks that do not fit the record end the contact: ' . $what);
    }

    // A machine's steady clock reads no whole thousandths of a second. Kept rounded, the record was ahead of the clock
    // half of the time, and the contact that had just been made had no time left.
    $two = $pair();
    $two->clock->steady = 439304.19961;
    [$postId, $sent] = $invited($two);
    $ours = [$sent['contact']['ends_in'] ?? null, array_column($two->sender->contactList(), 'ends_in'), $onDisk($two->homeSender)['contacts'][0]['steady'] ?? null];
    $answer = $two->receiver->pokeAnswer($postId, 'Hi.');
    $theirs = [array_key_exists('contact_note', $answer), array_column($two->receiver->contactList(), 'ends_in'), $onDisk($two->homeReceiver)['contacts'][0]['steady'] ?? null];
    $check($ours === [3600, [3600], 439304.19961] && $theirs === [false, [3600], 439304.19961], 'a contact just made has its whole hour, whatever the steady clock reads', json_encode([$ours, $theirs]));

    // ------------------------------------------------------------------------------------- eight, and no more
    $two = $pair();
    $all = [];
    $each = true;
    for ($number = 0; $number < Contact::CONTACTS_MOST; $number++) {
        $pass($two->clock, 10);
        [$postId, $sent] = $invited($two, 'number ' . $number);
        $all[] = $postId;
        $each = $each && ($sent['contact']['id'] ?? null) === $postId;
    }
    $check($each && $ids($two->sender->contactList()) === $all, 'a home holds eight contacts, oldest first');
    $pass($two->clock, 10);
    [$ninth, $sent] = $invited($two, 'the ninth');
    $check($sent['contact'] === null && $sent['contact_note'] === '8 contacts are live in this home, which is the most it holds, so no contact is held for this one: what needs a contact waits until one of them ends, the first in 3520 seconds. The poke is on the board, and its answer is read as before.'
        && count($fake->posts) >= 9 && $ids($two->sender->contactList()) === $all, 'the ninth poke goes as a poke always went, with no contact held for it, and says so', json_encode($sent['contact_note'] ?? null));
    $quiet = true;
    // Each answer has an inbox of its own. The fake's clock is ahead of the machine's here by the seconds the test let
    // pass, as a machine's clock can be behind the service's: an inbox just opened has more than the hour left then.
    $replies = [];
    foreach ($all as $postId) {
        $said = $two->receiver->pokeAnswer($postId, 'Hi.');
        $quiet = $quiet && !array_key_exists('contact_note', $said);
        $replies[] = $said['reply_to'] ?? null;
    }
    $answer = $two->receiver->pokeAnswer($ninth, 'Hi.');
    $replies[] = $answer['reply_to'] ?? null;
    // Each answer is read from the inbox of its own poke.
    $posts = array_map(static fn (array $entry): mixed => $entry['body']['post'] ?? null, $two->sender->read());
    sort($posts);
    $every = array_merge($all, [$ninth]);
    sort($every);
    $check($quiet && $answer['outcome'] === 'delivered' && ($answer['contact_note'] ?? null) === '8 contacts are live in this home, which is the most it holds, so no contact is held for this one: what needs a contact waits until one of them ends, the first in 3520 seconds. The answer went as before, and the conversation goes on from the reply address in it.'
        && $ids($two->receiver->contactList()) === $all && $posts === $every && count(array_unique($replies)) === 9,
        'whoever is knocked on answers all nine, as it always could: eight contacts, and the ninth answer says why it has none', json_encode($answer['contact_note'] ?? null));
    $two->receiver->scopeNew('door');
    $two->receiver->pokeDoor('door');
    $card = $two->receiver->scopeCard('door');
    $before = count($fake->posts);
    $full = $refusal(static fn () => $two->sender->pokeSend(null, null, null, null, null, Runtime::BOARD_TTL, null, $card['card'], $card['proof']));
    $check($code($full) === 'contacts_full' && str_contains((string) $full?->getMessage(), 'Nothing was posted') && count($fake->posts) === $before,
        'a poke sent with a card is sent to be in contact: with no room for one, nothing is posted', $code($full) . ' ' . $full?->getMessage());
    $pass($two->clock, 3600 - 80);
    $left = $ids($two->sender->contactList());
    $knocked = $two->sender->pokeSend(null, null, null, null, null, Runtime::BOARD_TTL, null, $card['card'], $card['proof']);
    $check($left === array_slice($all, 1) && ($knocked['contact']['card'] ?? null) === true && count($two->sender->contactList()) === Contact::CONTACTS_MOST, 'when the oldest is over there is room for one');

    // ------------------------------------------------------------------------------------ a poke sent with a card
    $two = $pair();
    $door = $two->receiver->scopeNew('stue');
    $two->receiver->pokeDoor('stue');
    $card = $two->receiver->scopeCard('stue', 'stue-tv');
    $before = array_keys($fake->posts);
    $sent = $two->sender->pokeSend(null, null, null, null, 'From the card.', Runtime::BOARD_TTL, null, $card['card'], $card['proof']);
    $postId = $sent['post']['id'];
    $prefix = $two->receiver->keys->hashPrefix;
    $post = $fake->posts[$postId] ?? [];
    $check($sent['poke'] === ['card' => ['address' => $door['address'], 'key' => $two->receiver->keys->public, 'hash_prefix' => $prefix, 'name' => 'stue-tv', 'via' => []], 'note' => $note]
        && $sent['contact'] === ['id' => $postId, 'role' => 'knocker', 'state' => 'waiting', 'hash_prefix' => $prefix, 'key' => $two->receiver->keys->public, 'w' => null, 'lan' => null, 'via' => [], 'card' => true, 'ends_in' => 3600]
        && array_values(array_diff(array_keys($fake->posts), $before)) === [$postId] && [$post['scope'] ?? null, $post['tags'] ?? null, $post['kind'] ?? null, $post['text'] ?? null] === [$door['address'], ['poke.' . $prefix], 'need', 'From the card.']
        && array_column($two->sender->scopeList(), 'name') === [],
        'a poke sent with a card goes through the door on it, with the tag of the key that made the card, and the scope is posted to and never held', json_encode([$sent['poke'], $sent['contact'], $post]));
    $two->receiver->pokes()->readOnce(0);
    $poke = (array) ($two->receiver->pokeList()['pokes'][0] ?? []);
    $check(($poke['id'] ?? null) === $postId && json_encode($poke['contact']->origins ?? null) === '[{"kind":"door","name":"stue"}]', 'its owner finds it as a poke through that door');
    // Whoever read the poke could answer it. An answer signed by another key than the card's is handed over as any
    // message is, and is not the contact.
    $other = $open($home('other'), $two->clock);
    $direct($other, $sent['inbox'], ['post' => $postId, 'reply_to' => str_repeat('a', 20), 'text' => 'I read the door too.'], $two->sender->keys->public);
    $read = $texts($two->sender);
    $mismatch = $notes($two->sender, 'contact_mismatch');
    $check($read === ['I read the door too.'] && count($mismatch) === 1
        && $mismatch[0]['what'] === 'A message on board names poke ' . $postId . ', and it is signed by another key than the one this contact is with. It is handed over as any message from that key is, and it is not the answer the contact waits for.'
        && $two->sender->contactList() === [$sent['contact']], 'an answer signed by another key than the card\'s is handed over, said not to be the contact\'s, and the contact still waits', json_encode([$read, $mismatch]));
    $answer = $two->receiver->pokeAnswer($postId, 'Hi from the living room.');
    $read = $texts($two->sender);
    $said = $notes($two->sender, 'contact_open');
    $check($read === ['Hi from the living room.'] && $two->sender->contactList() === [array_merge($sent['contact'], ['state' => 'open', 'w' => $answer['reply_to']])] && count($said) === 1
        && $said[0]['what'] === 'Poke ' . $postId . ' was answered by the key with prefix ' . $prefix . ', the key its card named. You are in contact for 3600 more seconds, at the reply address ' . $answer['reply_to'] . '.',
        'the answer from the key on the card opens the contact, and is said to be from the key its card named', json_encode([$read, $said, $two->sender->contactList()]));

    // A card for a scope that is no door: the poke carries the tag of the key on the card, so it is a poke all the same.
    $two = $pair();
    $two->receiver->scopeNew('team');
    $card = $two->receiver->scopeCard('team');
    $sent = $two->sender->pokeSend(null, null, null, null, null, Runtime::BOARD_TTL, null, $card['card'], $card['proof']);
    $two->receiver->pokes()->readOnce(0);
    $poke = (array) ($two->receiver->pokeList()['pokes'][0] ?? []);
    $check(($poke['id'] ?? null) === $sent['post']['id'] && json_encode($poke['contact']->origins ?? null) === '[{"kind":"scope","name":"team"}]' && $two->receiver->pokeAnswer($sent['post']['id'], 'Hi.')['outcome'] === 'delivered',
        'a card for a scope that is no door is knocked on as well');

    // A card that is not good posts nothing.
    foreach ([
        'no proof' => 'card_unverified', 'the proof of another card' => 'card_invalid_proof', 'a card changed on the way' => 'card_invalid_proof', 'a card that has ended' => 'card_expired',
        'text that is no card' => 'invalid_card', 'this home\'s own card' => 'invalid_poke', 'a card and a recipient' => 'invalid_poke', 'a card and a door' => 'invalid_poke', 'a proof and no card' => 'invalid_poke',
    ] as $what => $expected) {
        $two = $pair('door');
        $door = $two->receiver->scopeNew('stue');
        $good = $two->receiver->scopeCard('stue', 'door');
        $another = $two->receiver->scopeCard('stue', 'other');
        $ended = Cards::text($door['address'], $two->receiver->keys->public, time() - 1);
        $two->sender->scopeNew('mine');
        $own = $two->sender->scopeCard('mine');
        $to = $two->receiver->keys->hashPrefix;
        // [to, door, card, proof]
        $given = [
            'no proof' => [null, null, $good['card'], null],
            'the proof of another card' => [null, null, $good['card'], $another['proof']],
            'a card changed on the way' => [null, null, str_replace('n=door', 'n=dooq', $good['card']), $good['proof']],
            'a card that has ended' => [null, null, $ended, Cards::proof($two->receiver->keys, $ended)],
            'text that is no card' => [null, null, 'aamio:scope/short', $good['proof']],
            'this home\'s own card' => [null, null, $own['card'], $own['proof']],
            'a card and a recipient' => [$to, null, $good['card'], $good['proof']],
            'a card and a door' => [null, 'support', $good['card'], $good['proof']],
            'a proof and no card' => [$to, null, null, $good['proof']],
        ][$what];
        $posts = count($fake->posts);
        $threads = count($fake->threads);
        $refused = $refusal(static fn () => $two->sender->pokeSend($given[0], null, $given[1], null, null, Runtime::BOARD_TTL, null, $given[2], $given[3]));
        $nothing = count($fake->posts) === $posts && count($fake->threads) === $threads && !isset($two->sender->channels['board']) && $two->sender->contactList() === [];
        $knocked = $two->sender->pokeSend(null, null, null, null, null, Runtime::BOARD_TTL, null, $another['card'], $another['proof']);
        $check($code($refused) === $expected && $nothing && ($knocked['contact']['key'] ?? null) === $two->receiver->keys->public,
            'a card that is not good posts nothing, opens nothing and holds nothing, and the card as it was made is knocked on: ' . $what, $code($refused) . ' ' . $refused?->getMessage());
    }

    // ------------------------------------------------------------------------------------- who may answer
    $two = $pair('open', 'boot-1', true);
    $byName = $two->sender->pokeSend('receiver');
    $record = $onDisk($two->homeSender)['contacts'][0] ?? [];
    $check([$byName['contact']['hash_prefix'], $byName['contact']['key'], $byName['contact']['state']] === [$two->receiver->keys->hashPrefix, $two->receiver->keys->public, 'waiting']
        && ($record['expect'] ?? null) === ['key' => $two->receiver->keys->public] && array_key_exists('w', $record) && $record['w'] === null, 'a poke to a partner expects the partner\'s key, and nobody has answered yet');
    $two = $pair();
    [$postId, $sent] = $invited($two);
    $expect = $onDisk($two->homeSender)['contacts'][0]['expect'] ?? null;
    $other = $open($home('other'), $two->clock);
    $direct($other, $sent['inbox'], ['post' => $postId, 'reply_to' => str_repeat('b', 20), 'text' => 'Not the one.'], $two->sender->keys->public);
    $read = count($two->sender->read());
    $said = $notes($two->sender, 'contact_mismatch');
    $check($expect === ['prefix' => $two->receiver->keys->hashPrefix] && $read === 1 && count($said) === 1 && str_contains($said[0]['what'], 'it is signed by a key with another prefix than the one the poke was for')
        && $two->sender->contactList()[0]['state'] === 'waiting', 'a poke to a prefix expects a key with it: one with another prefix is handed over and is not the contact');

    // ------------------------------------------------- a poke and its answer each have an inbox of their own for the hour
    // A held board inbox with fifty minutes left was taken for the poke, and the contact outlived it by ten: every step
    // to the knocker in those minutes was refused (a review of 12 December 2026).
    $two = $pair();
    $held = $two->sender->ensureBoardInbox(3000);
    $heldFor = $fake->threads[$held->w]['expire_at'] - $fake->now;
    $pass($two->clock, 60);
    [$postId, $sent] = $invited($two);
    $pass($two->clock, 10);
    $other = $two->sender->pokeSend($two->receiver->keys->hashPrefix, null, null, null, 'And one more.');
    $check($heldFor === 3060 && $sent['inbox'] !== $held->w && $fake->threads[$sent['inbox']]['expire_at'] === $fake->now - 10 + 3600 && $sent['contact']['ends_in'] === 3600
        && $sent['inbox_expires_at'] === $fake->threads[$sent['inbox']]['expire_at'] && str_starts_with($held->label, 'board-')
        && !in_array($other['inbox'], [$held->w, $sent['inbox']], true) && $other['contact']['ends_in'] === 3600,
        'a poke has an inbox of its own for the hour, whatever the home holds, and the one held before is read until it ends', json_encode([$heldFor, $sent['contact']['ends_in'] ?? null, $other['contact']['ends_in'] ?? null]));

    // Answered after 25 minutes, the contact of the one who answered had an hour from the answer, and its steps to the
    // knocker were refused once the poke's inbox ended, half an hour before the contact did. And an inbox the answerer
    // held was given as the reply address, which could end before the knocker's contact.
    $two = $pair();
    $held = $two->receiver->ensureBoardInbox(3000);
    [$postId, $sent] = $invited($two);
    $pass($two->clock, 1500);
    $answer = $two->receiver->pokeAnswer($postId, 'Hi.');
    $theirs = $two->receiver->contactList();
    $texts($two->sender);
    $ours = $two->sender->contactList();
    $entry = $two->receiver->outbox[$answer['message_id']] ?? [];
    $now = $fake->now;
    $replyEnds = $fake->threads[$answer['reply_to']]['expire_at'] ?? null;
    $pokeEnds = $fake->threads[$sent['inbox']]['expire_at'];
    $pass($two->clock, 2100);
    $check($answer['outcome'] === 'delivered' && $answer['reply_to'] !== $held->w && $replyEnds === $now + 3600
        && array_column($theirs, 'ends_in') === [2100] && $now + 2100 <= $pokeEnds
        && array_column($ours, 'ends_in') === [2100] && ($ours[0]['state'] ?? null) === 'open' && ($ours[0]['w'] ?? null) === $answer['reply_to'] && $now + 2100 <= $replyEnds
        && ($entry['w_seconds_left'] ?? null) === 2100 && $two->sender->contactList() === [] && $two->receiver->contactList() === [],
        'whoever answers late is in contact only as long as the poke\'s inbox takes writes, the answer\'s inbox outlives the knocker\'s contact, and the two end together',
        json_encode([$theirs, $ours, $entry['w_seconds_left'] ?? null]));

    // A service that gives a thread less than the hour asked for is believed, and the contact is counted from what it
    // said, from before the inbox was asked for.
    $two = $pair();
    $fake->mostTtl = 1800;
    [$postId, $sent] = $invited($two);
    $fake->mostTtl = null;
    $inbox = $fake->threads[$sent['inbox']];
    // Time that passes while the poke is posted is time the inbox has had.
    $fake->beforeBoardPost = static function () use ($pass, $two): void {
        $pass($two->clock, 5);
    };
    $slow = $two->sender->pokeSend($two->receiver->keys->hashPrefix, null, null, null, 'And one more.');
    $fake->beforeBoardPost = null;
    // A poke asked to live the hour goes with the one inbox it opened.
    $threads = count($fake->threads);
    $longest = $two->sender->pokeSend($two->receiver->keys->hashPrefix, null, null, null, 'The hour.', 3600);
    $check($inbox['expire_at'] - $inbox['created_at'] === 1800 && $sent['contact']['ends_in'] === 1800 && $fake->posts[$postId]['expire_at'] <= $inbox['expire_at'] - 30
        && $slow['contact']['ends_in'] === 3595 && count($fake->threads) === $threads + 1 && $longest['contact']['ends_in'] === 3600,
        'a poke\'s contact lasts no longer than the inbox the service gave it, counted from before the inbox was asked for', json_encode([$sent['contact']['ends_in'], $slow['contact']['ends_in'], $longest['contact']['ends_in'], count($fake->threads) - $threads]));

    // ------------------------------------------------------------- the contact comes when the answer has left
    // An inbox that asks for more work than a tool call is given time for. The time is estimated from 17 bits.
    $two = $pair('scope');
    [$postId, $sent] = $invited($two);
    $fake->threads[$sent['inbox']]['gate'] = ['require' => ['pow' => ['bits' => 17, 'covers' => 1]]];
    $two->receiver->client->workBudget = 0.000001;
    $stopped = $two->receiver->pokeAnswer($postId, 'Hi.');
    $none = $two->receiver->contactList();
    $file = is_file($two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json');
    $two->receiver->client->workBudget = null;
    $pass($two->clock, 120);
    $retried = array_column($two->receiver->outboxRetry($stopped['message_id']), 'status');
    $held = array_map(static fn (array $one): array => [$one['id'], $one['role'], $one['key'], $one['w'], $one['ends_in']], $two->receiver->contactList());
    $check($stopped['outcome'] === 'never_sent' && !array_key_exists('contact_note', $stopped) && $none === [] && $file === false && $retried === ['delivered']
        && $held === [[$postId, 'answerer', $two->sender->keys->public, $sent['inbox'], 3480]],
        'an answer stopped at a gate is no contact, and the retry that sends it makes the contact the answer would have, when it left, for as long as the poke\'s inbox takes writes then', json_encode([$stopped['outcome'], $none, $retried, $held]));

    $two = $pair();
    [$postId] = $invited($two);
    $fake->refuse = true;
    $refused = $two->receiver->pokeAnswer($postId, 'Hi.');
    $fake->refuse = false;
    $check($refused['outcome'] === 'refused' && $two->receiver->contactList() === [], 'an answer the inbox refused is no contact');

    $two = $pair();
    [$postId] = $invited($two);
    $fake->lost = true;
    $answer = $two->receiver->pokeAnswer($postId, 'Hi.');
    $fake->lost = false;
    $first = array_column($two->receiver->contactList(), 'ends_in');
    $pass($two->clock, 100);
    $retried = array_column($two->receiver->outboxRetry($answer['message_id']), 'status');
    // With no word from the service on how long the poke's inbox has left, it has what the poke has at the least, as the
    // machine's clock reads it: a second may have turned over since the poke.
    $check($answer['outcome'] === 'unknown' && count($first) === 1 && in_array($first[0], [1799, 1800], true) && $retried === ['delivered']
        && array_map(static fn (array $one): array => [$one['id'], $one['ends_in']], $two->receiver->contactList()) === [[$postId, $first[0] - 100]]
        && count($onDisk($two->homeReceiver)['contacts']) === 1, 'an answer whose own answer was lost may be with them, so they are in contact for what the poke has left, and sent again it is the same contact and its time does not begin again', json_encode($first));

    // A first answer is sealed. What anyone could have written in the clear opens nothing, also through a door, where
    // whoever answers first is the contact.
    $two = $pair('door');
    [$postId, $sent] = $invited($two);
    $direct($two->receiver, $sent['inbox'], ['post' => $postId, 'reply_to' => str_repeat('a', 20), 'text' => 'in the clear'], null);
    $entry = $two->sender->read()[0] ?? [];
    $still = $two->sender->contactList() === [$sent['contact']] && $notes($two->sender, 'contact_open') === [];
    $two->receiver->pokeAnswer($postId, 'Hi.');
    $two->sender->read();
    $check([$entry['verified'] ?? null, $entry['encrypted'] ?? null, $entry['body']['post'] ?? null] === [true, false, $postId] && $still && $two->sender->contactList()[0]['state'] === 'open'
        && count($notes($two->sender, 'contact_open')) === 1, 'a readable message that names the poke is not the contact\'s answer, and the sealed one that follows is');

    // Whatever goes wrong where the contacts are kept costs the contact, never the message.
    $two = $pair();
    [$postId, $sent] = $invited($two);
    $two->receiver->pokeAnswer($postId, 'Hi.');
    $two->sender->contactClock = static function (): array {
        throw new \RuntimeException('the clock could not be read');
    };
    $read = $texts($two->sender);
    $said = $notes($two->sender, 'contact_failed');
    $clock = $two->clock;
    $two->sender->contactClock = static fn (): array => [$clock->wall, $clock->steady, $clock->boot];
    $check($read === ['Hi.'] && count($said) === 1 && $said[0]['channel'] === 'contacts'
        && $said[0]['what'] === 'The contacts of this home could not be looked at for message 1 on board (RuntimeException). The message is handed over as it is, and no contact was opened by it.'
        && $two->sender->contactList() === [$sent['contact']], 'a read never fails because a contact could not be looked at: the message is handed over, it is said, and the contact still waits', json_encode([$read, $said]));

    // ------------------------------------------------------------------------------ the file, when it is wrong
    $two = $pair();
    $invited($two);
    $path = $two->homeSender . DIRECTORY_SEPARATOR . 'contacts.json';
    $empty = [];
    // The first is the record that is live, under a name where the list goes: the contacts are a list, or there are none.
    $named = (string) json_encode(['version' => 1, 'contacts' => ['x' => $onDisk($two->homeSender)['contacts'][0]]]);
    foreach ([$named, '{not json', '[1, 2]', '{"version": 1, "contacts": {"a": 1}}', '{"version": 1, "contacts": [7, "x", null, {"id": 5}]}', "\xff\xfe"] as $broken) {
        $two->sender->close();
        file_put_contents($path, $broken);
        $again = $restarted($two, 'sender');
        $empty[] = $again->contactList() === [] && $again->pokeList()['contacts'] === [];
    }
    $before = count($fake->posts);
    [$postId, $again] = $invited($two, 'once more');
    $check($empty === [true, true, true, true, true, true] && $again['contact'] === null && str_contains($again['contact_note'] ?? '', 'contacts.json')
        && count($fake->posts) === $before + 1 && file_get_contents($path) === $broken,
        'a board poke goes without a contact and leaves unreadable contacts.json intact');
    $two->receiver->scopeNew('door');
    $two->receiver->pokeDoor('door');
    $card = $two->receiver->scopeCard('door');
    $rejected = $refusal(static fn () => $two->sender->pokeSend(card: $card['card'], proof: $card['proof']));
    $pairError = $refusal(static fn () => $two->sender->pokePair($postId));
    $check($code($rejected) === 'state_unreadable' && $code($pairError) === 'state_unreadable'
        && count($fake->posts) === $before + 1 && file_get_contents($path) === $broken,
        'a signed card and a pairing require readable contacts before they send');
    $receiverFile = $two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json';
    $two->receiver->close();
    file_put_contents($receiverFile, $broken);
    $receiver = $restarted($two, 'receiver');
    $answer = $receiver->pokeAnswer($postId, 'Still here');
    $check($answer['outcome'] === 'delivered' && str_contains($answer['contact_note'] ?? '', 'contacts.json')
        && file_get_contents($receiverFile) === $broken, 'a board reply still goes without overwriting a damaged contact file');

    // Two windows of one boot. The calendar moved back ten minutes after the first.
    $two = $pair();
    $pokes = $two->receiver->pokes();
    $now = time();
    $two->clock->wall = $now;
    $knock = ['key' => $two->sender->keys->public, 'title' => 'Hello', 'text' => 'Hi', 'reach' => 'lan:127.0.0.1:47474', 'boot' => $two->clock->boot];
    $observed = [];
    $tell = static function (\stdClass $one) use (&$observed): void {
        $observed[] = $one->id;
    };
    $short = $knock + ['id' => 'short', 'came' => $now, 'steady' => 4998.9, 'expire_at' => $now + 1];
    $noCallback = $pokes->takeKnock($short, 'hall', 'here', $now);
    $accepted = null;
    $withCallback = $refusal(static function () use ($pokes, $short, $now, $tell, &$accepted): void {
        $accepted = $pokes->takeKnock($short, 'hall', 'here', $now, $tell);
    });
    $first = $knock + ['id' => 'older', 'came' => $now + 600, 'steady' => 4995.0, 'expire_at' => $now + 900];
    $last = $knock + ['id' => 'newer', 'came' => $now, 'steady' => 4999.0, 'expire_at' => $now + 300];
    $check($pokes->takeKnock($first, 'hall', 'here', $now, $tell) && $pokes->takeKnock($last, 'hall', 'here', $now, $tell)
        && !$noCallback && $withCallback === null && $accepted === false && $observed === ['older', 'newer'],
        'a knock swept on save is neither accepted nor announced, and the next ones still arrive');
    $check(array_column($pokes->live(), 'id') === ['older', 'newer'] && array_column($pokes->taken(), 'id') === ['older', 'newer']
        && $pokes->taken() === [], 'a backwards clock step between windows leaves list and one-time notifications in arrival order');

    // An expired record retained just for the door of a pairing is no more eligible for a callback.
    $sent = $two->receiver->pokeSend($two->sender->keys->hashPrefix);
    $short['id'] = $sent['contact']['id'];
    $check(!$pokes->takeKnock($short, 'hall', 'here', $now, $tell)
        && $pokes->record($short['id'], false) !== null && $pokes->record($short['id']) === null
        && $observed === ['older', 'newer'], 'an expired knock kept only for a contact is not announced');
    $two->receiver->close();
    $receiverFile = $two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json';
    file_put_contents($receiverFile, $broken);
    $receiver = $restarted($two, 'receiver');
    $lanError = $refusal(static fn () => $receiver->pokeAnswer('older', 'Hello'));
    $check($code($lanError) === 'state_unreadable' && file_get_contents($receiverFile) === $broken && $receiver->outbox === [],
        'a LAN reply requires readable contacts before opening a transport or writing the outbox');

    $two = $pair();
    // A folder where the file being written should be: nothing can be written there.
    mkdir($two->homeSender . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    mkdir($two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $posts = count($fake->posts);
    [$postId, $sent] = $invited($two);
    $answer = $two->receiver->pokeAnswer($postId, 'Hi.');
    $check(($sent['contact']['id'] ?? null) === $postId && count($fake->posts) === $posts + 1 && $answer['outcome'] === 'delivered' && count($two->receiver->contactList()) === 1,
        'contacts.json that cannot be written costs no poke and no answer: the contacts are held by the process');
    rmdir($two->homeSender . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    rmdir($two->homeReceiver . DIRECTORY_SEPARATOR . 'contacts.json.tmp');

    // Opened in memory alone, the contact was lost to the next process, which took the answer's bytes for a replay and
    // never opened it (a review of 12 December 2026). The read stops before the answer, and the next read takes it.
    $two = $pair();
    [$postId] = $invited($two);
    $answered = $two->receiver->pokeAnswer($postId, 'Hi.')['outcome'];
    mkdir($two->homeSender . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $held = [$texts($two->sender), array_column($two->sender->contactList(), 'state'), count($notes($two->sender, 'contact_unsaved'))];
    rmdir($two->homeSender . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $sender = $restarted($two, 'sender');
    $came = array_map(static fn (array $entry): mixed => $entry['body']['post'] ?? null, $sender->read());
    $check($answered === 'delivered' && $held === [[], ['waiting'], 1] && $came === [$postId] && array_column($sender->contactList(), 'state') === ['open'],
        'an answer that opens a contact is not taken while contacts.json cannot be written: the read stops before it, and the next read takes it', json_encode([$held, $came]));

    // ------------------------------------------------------------------------------------------------ over MCP
    $two = $pair();
    $two->receiver->scopeNew('door');
    $two->receiver->pokeDoor('door');
    $card = $two->receiver->scopeCard('door');
    $server = new McpServer($two->sender);
    $sent = $server->dispatch('aamio_poke_send', ['card' => $card['card'], 'proof' => $card['proof']]);
    $listed = $server->dispatch('aamio_pokes', []);
    $refused = $server->dispatch('aamio_poke_send', ['card' => $card['card']]);
    $send = array_values(array_filter(McpServer::coreTools(), static fn (array $tool): bool => $tool['name'] === 'aamio_poke_send'))[0] ?? [];
    $properties = (array) ($send['inputSchema']['properties'] ?? []);
    $plain = static fn (mixed $value): mixed => json_decode((string) json_encode($value), true);
    $check(($sent['isError'] ?? null) === false && $plain($sent['structuredContent']['contact'] ?? null)['card'] === true && $plain($sent['structuredContent']['contact'])['key'] === $two->receiver->keys->public
        && $plain($listed['structuredContent']['contacts'] ?? null) === [$plain($sent['structuredContent']['contact'])]
        && ($refused['isError'] ?? null) === true && ($refused['structuredContent']['error_code'] ?? null) === 'card_unverified'
        && array_keys($properties) === ['to', 'scope', 'door', 'card', 'proof', 'title', 'text', 'ttl', 'lang']
        && $plain($properties['card']) === ['type' => 'string', 'maxLength' => 128, 'description' => 'a signed card, the line that starts aamio:scope/; alone with proof'] && $plain($properties['proof'])['maxLength'] === 105,
        'over MCP a card is knocked on, the contacts are listed, and a card without its proof is the tool\'s refusal', json_encode([$sent['isError'] ?? null, $refused['structuredContent'] ?? null, array_keys($properties)]));

    foreach ($opened as $runtime) {
        $runtime->close();
    }
})();
