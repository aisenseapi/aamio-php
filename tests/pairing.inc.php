<?php

declare(strict_types=1);

// Included by runtime.php, sharing its fake service and its checks.
//
// Pairing: two keys in contact become partners, when each owner has said the six digits the other side shows. The
// steps, the code and what each side makes of a step are held by pair_vectors.json; here it is the runtime that keeps
// the pairing with its contact, sends and reads the steps, takes each owner's word and writes the partner. The checks
// follow the tests aamio-python and the Node runtime have for the same thing, since the two sides of a pairing may run
// any two of the runtimes, and a home is shared.
use Aamio\Addons;
use Aamio\Cards;
use Aamio\Codec;
use Aamio\Coded;
use Aamio\Contact;
use Aamio\Keys;
use Aamio\McpServer;
use Aamio\Pair;
use Aamio\Runtime;
use Aamio\SendFailed;

echo "pairing\n";

(static function () use ($check, $fake, $root): void {
    $silent = static function (string $line): void {
    };
    // The fake keeps the time it was made at, and the runtime reads the machine's clock: here they are the same again.
    $fake->now = time();
    $made = 0;
    $home = static function (string $name) use ($root, &$made): string {
        $path = $root . DIRECTORY_SEPARATOR . 'pairing-' . (++$made) . '-' . $name;
        mkdir($path, 0700, true);

        return $path;
    };
    // And the fake service's clock with them, in whole seconds as the service counts them: what the service says an
    // address has left moves as the test's time does.
    $pass = static function (\stdClass $clock, int|float $seconds) use ($fake): void {
        $clock->wall += $seconds;
        $clock->steady += $seconds;
        $before = (int) floor($clock->passed ?? 0.0);
        $clock->passed = ($clock->passed ?? 0.0) + $seconds;
        $fake->now += (int) floor($clock->passed) - $before;
    };
    $open = static function (string $path, \stdClass $clock) use ($silent): Runtime {
        $runtime = new Runtime($path, 'https://fake.test', null, true, $silent);
        $runtime->contactClock = static fn (): array => [$clock->wall, $clock->steady, $clock->boot];

        return $runtime;
    };
    $onDisk = static fn (Runtime $runtime): array => json_decode((string) file_get_contents($runtime->home . DIRECTORY_SEPARATOR . 'contacts.json'), true, 512, JSON_THROW_ON_ERROR);
    $kept = static function (Runtime $runtime, string $postId) use ($onDisk): ?array {
        foreach ($onDisk($runtime)['contacts'] as $one) {
            if ($one['id'] === $postId) {
                return $one['pair'] ?? null;
            }
        }

        return null;
    };
    $refusal = static function (callable $act): ?\Throwable {
        try {
            $act();
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    };
    $code = static fn (?\Throwable $error): ?string => $error instanceof Coded ? $error->errorCode() : ($error === null ? null : get_class($error));
    $refused = static fn (callable $act): ?string => $code($refusal($act));
    $notes = static fn (Runtime $runtime, string $state): array => array_values(array_filter($runtime->attentionTaken(), static fn (array $one): bool => ($one['state'] ?? null) === $state));
    // The steps of a pairing a read hands over, as whoever reads the messages sees them.
    $steps = static function (Runtime $runtime): array {
        $found = [];
        foreach ($runtime->read() as $entry) {
            if (is_array($entry['body']['data'] ?? null) && array_key_exists('aamio_pair', $entry['body']['data'])) {
                $found[] = $entry['body']['data']['aamio_pair'];
            }
        }

        return $found;
    };
    $taken = static fn (Runtime $runtime): array => array_column($steps($runtime), 'taken');
    $names = static fn (Runtime $runtime): array => array_column($runtime->partnerList(), 'name');
    $view = static fn (string $state, string $by, array $more = []): array => array_merge(
        ['state' => $state, 'started_by' => $by, 'code' => null, 'you' => null, 'they' => null, 'name' => null, 'bound' => null, 'why' => null], $more);

    // Two homes in contact: the sender knocked, the receiver answered, and the sender has read the answer. With a
    // card, the receiver made it and the sender knocked on it.
    $inContact = static function (?callable $knock = null) use ($home, $open, $fake): \stdClass {
        // The fake's clock goes on from the machine's for each two homes, as a new service would.
        $fake->now = time();
        $two = (object) ['clock' => (object) ['wall' => 1797000000, 'steady' => 5000.0, 'boot' => 'boot-1']];
        $two->sender = $open($home('sender'), $two->clock);
        $two->receiver = $open($home('receiver'), $two->clock);
        $two->sent = $knock === null ? $two->sender->pokeSend($two->receiver->keys->hashPrefix) : $knock($two);
        [$status] = $two->receiver->pokes()->readOnce(0);
        if ($status !== 200) {
            throw new \RuntimeException('the fake board answered ' . $status);
        }
        $two->postId = $two->sent['post']['id'];
        $two->answer = $two->receiver->pokeAnswer($two->postId, 'Hi.');
        $two->sender->read();
        $two->sender->attentionTaken();

        return $two;
    };
    // Two in contact with the six digits known on both sides.
    $toTheCode = static function (string $starter = 'knocker') use ($inContact, $taken): \stdClass {
        $two = $inContact();
        [$first, $second] = $starter === 'knocker' ? [$two->sender, $two->receiver] : [$two->receiver, $two->sender];
        $two->went = [$first->pokePair($two->postId)['did'], $taken($second), $second->pokePair($two->postId)['did'], $taken($first)];
        $two->code = $first->pokePair($two->postId)['contact']['pair']['code'];
        $two->went[] = $taken($second);
        $first->attentionTaken();
        $second->attentionTaken();

        return $two;
    };
    $wentRight = static fn (\stdClass $two): bool => $two->went === ['asked', ['asked'], 'joined', ['answered'], ['code']];
    // The same home after its process stopped and started again.
    $restarted = static function (\stdClass $two, string $side) use ($open): Runtime {
        $path = $two->$side->home;
        $two->$side->close();
        $two->$side = $open($path, $two->clock);

        return $two->$side;
    };
    // A step written straight at the other side's board inbox, sealed and signed, as any client could write it.
    $stepFrom = static function (\stdClass $two, string $from, array $step): void {
        [$sender, $recipient, $w] = $from === 'receiver' ? [$two->receiver, $two->sender, $two->sent['inbox']] : [$two->sender, $two->receiver, $two->answer['reply_to']];
        $sender->client->send($w, $sender->keys->seal($recipient->keys->public, Codec::json(['from' => $sender->keys->hashPrefix, 'text' => Pair::TEXT, 'data' => ['aamio_pair' => ['v' => 1] + $step]])), true, null);
    };
    $other = static fn (string $digits): string => str_pad((string) (((int) $digits + 1) % 1000000), 6, '0', STR_PAD_LEFT);
    $newName = 'a new partner\'s name is 1 to 32 letters, digits, dots, dashes and underscores, starting with a letter or a digit. '
        . 'A name that is in the address book already stays as it is, and is given exactly to replace its key';

    // ------------------------------------------------- two in contact become partners when both owners say the digits
    $two = $inContact();
    [$knocker, $answerer, $postId] = [$two->sender, $two->receiver, $two->postId];
    $asked = $knocker->pokePair($postId);
    $mine = $kept($knocker, $postId);
    $check($asked['did'] === 'asked' && $asked['contact']['pair'] === $view('invited', 'you') && !array_key_exists('outbox', $asked)
        && $asked['note'] === 'You asked to become partners. Nothing more happens until they join: a read brings their number in, and aamio poke pair ' . $postId . ' then shows the six digits.',
        'whoever starts asks, and waits for the other side to join', json_encode($asked));
    $check(array_keys($mine) === Pair::FIELDS && $mine['role'] === 'a' && $mine['commit'] === Pair::commitment($postId, $knocker->keys->public, $answerer->keys->public, $mine['mine']) && strlen($mine['mine']) === 32
        && $mine['out']['step'] === 'commit' && isset($knocker->outbox[$mine['out']['id']]) && array_keys($onDisk($knocker)['contacts'][0]) === array_merge(Contact::CONTACT_FIELDS, ['pair']),
        'its number is locked in a commitment, and the pairing is kept with its contact, after the fields a contact has', json_encode($mine));
    $waiting = $knocker->pokePair($postId);
    $check($waiting['did'] === 'nothing' && $waiting['contact']['pair']['state'] === 'invited', 'asked again it waits, and sends nothing');

    $came = $steps($answerer);
    $said = $notes($answerer, 'pair_asked');
    $check($came === [['id' => $postId, 'step' => 'commit', 'taken' => 'asked', 'note' => 'They ask to become partners. aamio poke pair ' . $postId . ' joins, and nothing is sent before you do.']]
        && count($said) === 1 && $said[0]['channel'] === 'contact ' . $postId && $said[0]['what'] === 'Pairing with the contact ' . $postId . ': ' . $came[0]['note']
        && $steps($knocker) === [] && $kept($answerer, $postId)['state'] === 'asked' && $kept($answerer, $postId)['mine'] === null && $answerer->pokeList()['contacts'][0]['pair']['state'] === 'asked',
        'a read on the other side takes the step and sends nothing: joining is its owner\'s to do', json_encode($came));
    $joined = $answerer->pokePair($postId);
    $check($joined['did'] === 'joined' && $joined['contact']['pair']['state'] === 'joined' && $joined['contact']['pair']['started_by'] === 'them'
        && $joined['note'] === 'You joined. A read brings their number in, and aamio poke pair ' . $postId . ' then shows the six digits.', 'the other side joins with a number of its own');

    $got = $taken($knocker);
    $stepNotes = count($notes($knocker, 'pair_step'));
    $shown = $knocker->pokePair($postId);
    $digits = Pair::code($postId, $knocker->keys->public, $answerer->keys->public, $mine['mine'], $kept($answerer, $postId)['mine']);
    $check($got === ['answered'] && $stepNotes === 1 && $shown['did'] === 'showed' && $shown['contact']['pair']['state'] === 'code' && $shown['contact']['pair']['code'] === $digits
        && $shown['note'] === 'This side shows ' . $digits . '. Get the six digits the other side shows by a way you trust, side by side or read aloud, and never in a message through this contact. '
            . 'When they are the same: aamio poke pair ' . $postId . ' --code DIGITS --name NAME, with their digits and the name you want them under. '
            . 'When they differ, somebody may stand between you: aamio poke pair ' . $postId . ' --no ends it, and nobody is added.',
        'whoever started shows its number, and knows the six digits', json_encode($shown));
    $got = $taken($answerer);
    $seen = $answerer->pokePair($postId);
    $check($got === ['code'] && $seen['did'] === 'nothing' && $seen['contact']['pair']['code'] === $digits, 'and both sides show the same six digits');

    $yes = $knocker->pokePair($postId, $digits, 'kari');
    $check($yes['did'] === 'said_yes' && $yes['contact']['pair']['you'] === 'yes' && $yes['contact']['pair']['state'] === 'code' && $knocker->partnerList() === []
        && $yes['note'] === 'You have said yes. When their yes has come, which a read brings in, kari is written as your partner.' && $knocker->pokePair($postId, $digits, 'kari')['did'] === 'nothing',
        'one owner\'s yes writes nobody, and said again it is the same yes', json_encode($yes));
    $got = $taken($answerer);
    $before = $answerer->partnerList();
    $done = $answerer->pokePair($postId, substr($digits, 0, 3) . ' ' . substr($digits, 3), 'ola');
    $check($got === ['heard_yes'] && $before === [] && $done['did'] === 'said_yes' && $done['contact']['pair'] === $view('done', 'them', ['you' => 'yes', 'they' => 'yes', 'name' => 'ola'])
        && $answerer->partnerList() === [['name' => 'ola', 'key' => $knocker->keys->public, 'hash_prefix' => $knocker->keys->hashPrefix]]
        && $done['note'] === 'ola is your partner now, in the address book. The contact ends at its time, and the partner stays.' && $knocker->partnerList() === [],
        'their yes alone writes nobody, and the partner is written when this owner has said yes and theirs has come', json_encode($done));
    $got = $taken($knocker);
    $told = $notes($knocker, 'pair_done');
    $check($got === ['agreed'] && $knocker->partnerList() === [['name' => 'kari', 'key' => $answerer->keys->public, 'hash_prefix' => $answerer->keys->hashPrefix]]
        && count($told) === 1 && $told[0]['what'] === 'The contact ' . $postId . ' is your partner now, as kari in the address book.' && $kept($knocker, $postId)['state'] === 'done' && $kept($answerer, $postId)['state'] === 'done'
        && $knocker->pokeList()['contacts'][0]['pair'] === $view('done', 'you', ['you' => 'yes', 'they' => 'yes', 'name' => 'kari']),
        'and on the side that said yes first, as the read that brought their yes ended', json_encode($told));
    $check(in_array($answerer->keys->public, $fake->threads[$knocker->whoami()['inbox']]['allow'], true) && in_array($knocker->keys->public, $fake->threads[$answerer->whoami()['inbox']]['allow'], true)
        && $knocker->pokePair($postId)['did'] === 'nothing' && $taken($answerer) === [], 'the inbox of each names the other\'s key, and the contact goes on to its end with its one pairing behind it');

    // ------------------------------------------------------------------------------------ the one who was knocked on starts
    $two = $toTheCode('answerer');
    [$mine, $theirs] = [$kept($two->receiver, $two->postId), $kept($two->sender, $two->postId)];
    $check($wentRight($two) && [$mine['role'], $theirs['role']] === ['a', 'b'] && $two->code === Pair::code($two->postId, $two->receiver->keys->public, $two->sender->keys->public, $mine['mine'], $theirs['mine'])
        && $theirs['code'] === $two->code && $mine['code'] === $two->code, 'the one who was knocked on can start, and the keys are counted with the starter\'s first');
    $went = [$two->sender->pokePair($two->postId, $two->code, 'kari')['did'], $taken($two->receiver), $two->receiver->pokePair($two->postId, $two->code, 'ola')['contact']['pair']['state'], $taken($two->sender)];
    $check($went === ['said_yes', ['heard_yes'], 'done', ['agreed']] && $names($two->sender) === ['kari'] && $names($two->receiver) === ['ola'], 'and both become partners the same way', json_encode($went));

    // ------------------------------------------------------------------------------------------------ both start at once
    $two = $inContact();
    $postId = $two->postId;
    $both = [$two->sender->pokePair($postId)['did'], $two->receiver->pokePair($postId)['did']];
    [$stays, $yields] = strcmp($two->sender->keys->public, $two->receiver->keys->public) < 0 ? [$two->sender, $two->receiver] : [$two->receiver, $two->sender];
    $locked = $kept($yields, $postId)['mine'];
    $held = $steps($stays);
    $gave = $steps($yields);
    $after = $kept($yields, $postId);
    $check($both === ['asked', 'asked'] && array_column($held, 'taken') === ['kept'] && $held[0]['note'] === 'Both of you asked at once, and their side gives way. Nothing is to be done until their number comes.'
        && $kept($stays, $postId)['state'] === 'invited' && $notes($stays, 'pair_asked') === [] && array_column($gave, 'taken') === ['gave_way']
        && $gave[0]['note'] === 'Both of you asked at once, and this side gives way: aamio poke pair ' . $postId . ' joins theirs.'
        && [$after['role'], $after['state'], $after['mine'], $after['commit'], $after['out']] === ['b', 'asked', null, $kept($stays, $postId)['commit'], null],
        'when both start at once, the key that sorts first stays and the other gives way, its own number forgotten', json_encode([$held, $gave, $after]));
    $went = [$yields->pokePair($postId)['did'], $kept($yields, $postId)['mine'] !== $locked, $taken($stays)];
    $digits = $stays->pokePair($postId)['contact']['pair']['code'];
    $check($went === ['joined', true, ['answered']] && $taken($yields) === ['code'] && $yields->pokePair($postId)['contact']['pair']['code'] === $digits
        && $digits === Pair::code($postId, $stays->keys->public, $yields->keys->public, $kept($stays, $postId)['mine'], $kept($yields, $postId)['mine']), 'and it answers with a number of its own');

    // ------------------------------------------------------------------------------------------------------------- a no
    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $no = $receiver->pokePair($postId, null, null, true);
    $came = $steps($sender);
    $theirs = $kept($sender, $postId);
    $check($no['did'] === 'said_no' && $no['contact']['pair'] === $view('over', 'them', ['you' => 'no', 'why' => 'refused_here'])
        && $no['note'] === 'You said no, so the pairing is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.'
        && array_column($came, 'taken') === ['refused'] && $came[0]['note'] === 'They said no, so the pairing is over and nobody is added. This contact takes no new one: a new pairing needs a new poke.'
        && count($notes($sender, 'pair_over')) === 1 && [$theirs['state'], $theirs['why'], $theirs['heard']] === ['over', 'refused_there', 'no'], 'a no ends the pairing on both sides', json_encode([$no, $came]));
    $after = [];
    foreach ([$sender, $receiver] as $runtime) {
        $again = $runtime->pokePair($postId);
        $after[] = [$again['did'], $again['contact']['pair']['state'], $runtime->pokePair($postId, $digits, 'kari')['did'], $runtime->pokePair($postId, null, null, true)['did']];
    }
    $silence = [$steps($sender), $steps($receiver)];
    $stepFrom($two, 'sender', ['id' => $postId, 'step' => 'commit', 'commit' => str_repeat('ab', 32)]);
    $late = $steps($receiver);
    $check($after === [['nothing', 'over', 'nothing', 'nothing'], ['nothing', 'over', 'nothing', 'nothing']] && $silence === [[], []]
        && $sender->pokePair($postId)['note'] === 'They said no, so the pairing is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.'
        && array_column($late, 'taken') === ['over'] && $late[0]['note'] === 'The pairing with this contact is over, so this changes nothing.'
        && $sender->partnerList() === [] && $receiver->partnerList() === [] && $sender->contactList()[0]['state'] === 'open',
        'and the contact takes no new one: nothing is sent, the digits say nothing any more, and a new commitment is not taken', json_encode([$after, $late]));

    // ------------------------------------------------------------------------------------------------ digits that differ
    $two = $toTheCode();
    $wrong = $refusal(static fn () => $two->sender->pokePair($two->postId, $other($two->code), 'kari'));
    $check($code($wrong) === 'pair_code_differs' && $wrong->getMessage() === 'those are not the six digits this side shows, so nothing was said. If they were typed wrong, give them again. If the other side really shows other '
        . 'digits than this side, somebody may stand between you: aamio poke pair ' . $two->postId . ' --no ends it, and nobody is added'
        && $kept($two->sender, $two->postId)['said'] === null && $steps($two->receiver) === [] && $two->sender->pokePair($two->postId, $two->code, 'kari')['did'] === 'said_yes',
        'digits that are not this side\'s say nothing, and the right ones can still be said', $wrong?->getMessage() ?? '');

    // ------------------------------------------------------------------------------------------- an inbox that is gone
    $two = $toTheCode();
    $two->sender->pokePair($two->postId, $two->code, 'kari');
    $heard = $taken($two->receiver);
    unset($fake->threads[$two->sent['inbox']]);
    $failed = $refusal(static fn () => $two->receiver->pokePair($two->postId, $two->code, 'ola'));
    $after = $two->receiver->pokePair($two->postId)['note'];
    $held = $kept($two->receiver, $two->postId);
    $check($heard === ['heard_yes'] && $failed instanceof SendFailed && $failed->status === 410 && !isset($fake->threads[$two->sent['inbox']]) && str_starts_with($after, 'A step from this side could not be delivered: the other side\'s reply address refused it')
        && [$held['state'], $held['why'], $two->receiver->partnerList()] === ['over', 'unreachable', []],
        'a step to an inbox that is gone is not sent, and ends the pairing as unreachable', json_encode([$heard, $failed?->getMessage(), $after, $held['state'] ?? null]));

    // ------------------------------------------------------------------------------------- what is refused before it begins
    $two = $inContact();
    [$knocker, $postId] = [$two->sender, $two->postId];
    $wrongs = [];
    foreach ([[str_repeat('0', 32), null, null, false, 'contact_not_found'], ['', null, null, false, 'invalid_pair'], [7, null, null, false, 'invalid_pair'], [null, null, null, false, 'invalid_pair'],
        [str_repeat('x', 257), null, null, false, 'invalid_pair'], ["half \xed\xa0\xbd", null, null, false, 'invalid_pair'], [$postId, '12345', null, false, 'invalid_pair'], [$postId, '1234567', null, false, 'invalid_pair'],
        [$postId, 'abcdef', null, false, 'invalid_pair'], [$postId, 123456, null, false, 'invalid_pair'], [$postId, '12 34', null, false, 'invalid_pair'], [$postId, '', null, false, 'invalid_pair'],
        [$postId, null, 'kari', false, 'invalid_pair'], [$postId, '123456', null, true, 'invalid_pair'], [$postId, null, null, 'yes', 'invalid_pair'], [$postId, null, null, true, 'pair_not_begun'],
        [$postId, '123456', null, false, 'pair_no_code']] as [$id, $digits, $name, $no, $want]) {
        $said = $refused(static fn () => $knocker->pokePair($id, $digits, $name, $no));
        if ($said !== $want) {
            $wrongs[] = json_encode([$id, $digits, $name, $no]) . ' gave ' . json_encode($said);
        }
    }
    $check($wrongs === [] && !array_key_exists('pair', $onDisk($knocker)['contacts'][0]) && $steps($two->receiver) === [], 'what poke pair refuses before anything is begun, and none of it begins a pairing', implode('; ', $wrongs));
    $knocker->pokePair($postId);
    $check($refused(static fn () => $knocker->pokePair($postId, '123456')) === 'pair_no_code' && $taken($two->receiver) === ['asked'] && $refused(static fn () => $two->receiver->pokePair($postId, '123456')) === 'pair_no_code',
        'and there are no digits to say while a side waits for the other\'s number');
    $clock = (object) ['wall' => 1797000000, 'steady' => 5000.0, 'boot' => 'boot-1'];
    [$a, $b] = [$open($home('sender'), $clock), $open($home('receiver'), $clock)];
    $unanswered = $a->pokeSend($b->keys->hashPrefix)['post']['id'];
    $b->pokes()->readOnce(0);
    $early = $refusal(static fn () => $a->pokePair($unanswered));
    $check($code($early) === 'pair_not_open' && str_contains($early->getMessage(), 'has not been answered yet') && $refused(static fn () => $b->pokePair($unanswered)) === 'contact_not_found',
        'a poke that has not been answered is nobody to pair with, and whoever received it holds no contact before it answers');

    // --------------------------------------------------------------------------------------------- the name of the partner
    $two = $toTheCode();
    [$answerer, $postId, $digits] = [$two->receiver, $two->postId, $two->code];
    $stranger = Keys::generate()->public;
    $answerer->partnerAdd('ola', $stranger);
    $wrongs = [];
    foreach (['Ola Nordmann', str_repeat('x', 33), '-ola', 'ola!', '_ola', "tab\there"] as $bad) {
        $said = $refusal(static fn () => $answerer->pokePair($postId, $digits, $bad));
        if ($code($said) !== 'invalid_name' || $said->getMessage() !== $newName) {
            $wrongs[] = $bad;
        }
    }
    $takenName = $refusal(static fn () => $answerer->pokePair($postId, $digits, 'ola'));
    $check($wrongs === [] && $refused(static fn () => $answerer->pokePair($postId, $digits)) === 'pair_name_needed' && $code($takenName) === 'pair_name_taken'
        && $takenName->getMessage() === 'ola is in the address book with another key, and a pairing never takes a name from a partner. Give another name'
        && $kept($answerer, $postId)['said'] === null && $steps($two->sender) === [], 'the name of the partner is the owner\'s: one that is none, none at all and another partner\'s are no yes', implode(', ', $wrongs));
    $check($answerer->pokePair($postId, $digits, "K\u{e5}re.2")['contact']['pair']['name'] === "K\u{e5}re.2" && array_column($answerer->partnerList(), 'key', 'name') === ['ola' => $stranger],
        'letters are letters in every alphabet, and nobody is added by one yes');

    // The address book as full as it may be, of partners who are nobody here.
    $fill = static function (Runtime $runtime): void {
        (function (): void {
            $this->partners = array_map(static fn (int $number): array => ['name' => 'p' . $number, 'key' => Keys::generate()->public], range(0, Runtime::MAX_PARTNERS - 1));
        })->call($runtime);
    };
    $two = $toTheCode();
    [$sender, $answerer, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $fill($answerer);
    $fullBook = $refusal(static fn () => $answerer->pokePair($postId, $digits, 'ola'));
    $check($code($fullBook) === 'partners_full' && $fullBook->getMessage() === 'the address book holds 100 partners, and an inbox names at most 100, so there is no room for this one and nothing was sent. '
        . 'Take out one you no longer need with aamio partner remove NAME, then do this again' && $refused(static fn () => $answerer->pokePairName($postId, 'ola')) === 'partners_full'
        && $kept($answerer, $postId)['said'] === null && $steps($sender) === [], 'a full address book is said before the yes goes, so the other side writes no partner this one could not', json_encode($fullBook?->getMessage()));
    // The key the contact is with is in the book already: the pairing adds nobody.
    (function () use ($sender): void {
        $this->partners[0] = ['name' => 'naboen', 'key' => $sender->keys->public];
    })->call($answerer);
    $called = $answerer->pokePair($postId, $digits)['contact']['pair']['name'];
    $sender->pokePair($postId, $digits, 'kari');
    $check($called === 'naboen' && $taken($answerer) === ['agreed'] && $kept($answerer, $postId)['state'] === 'done' && count($answerer->partnerList()) === 100, 'and a partner the book has already is paired with, full or not');
    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $receiver->pokePair($postId, $digits, 'ola');
    $fill($receiver);
    $sender->pokePair($postId, $digits, 'kari');
    $got = $taken($receiver);
    $told = $notes($receiver, 'pair_not_finished');
    $check($got === ['agreed'] && $receiver->partnerByName('ola') === null && count($told) === 1 && $told[0]['what'] === 'Both of you have said yes in the pairing with the contact ' . $postId . ', and the partner could not be written: '
        . 'the address book holds 100 partners, and an inbox names at most 100, so ola was not added. Take out one you no longer need with aamio partner remove NAME, then do this again. '
        . 'aamio poke pair ' . $postId . ' tries again while the contact lives; aamio partner add NAME KEY adds them by hand.', 'an address book that filled up after the yes is said', json_encode($told));
    $receiver->partnerRemove('p0');
    $check($receiver->pokePair($postId)['contact']['pair']['state'] === 'done' && $receiver->partnerByName('ola')['key'] === $sender->keys->public, 'and the partner is written when there is room');

    // ---------------------------------------------------------------------------------------- a card, and what it names
    // The whole pairing, the sender first: what each side answered to its yes.
    $through = static function (\stdClass $two, array $called = ['kari', 'ola']) use ($taken): array {
        [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
        $went = [$sender->pokePair($postId)['did'], $taken($receiver), $receiver->pokePair($postId)['did'], $taken($sender)];
        $digits = $sender->pokePair($postId)['contact']['pair']['code'];
        $went[] = $taken($receiver);
        $first = $sender->pokePair($postId, $digits, $called[0]);
        $went[] = $taken($receiver);
        $second = $receiver->pokePair($postId, $digits, $called[1]);
        $went[] = $taken($sender);

        return [$first, $second, $went === ['asked', ['asked'], 'joined', ['answered'], ['code'], ['heard_yes'], ['agreed']]];
    };
    // A card the receiver signed, with the media it names written by hand: nothing of a transport is started for it.
    $carded = static fn (?array $via = null, ?string $name = 'stue-tv', bool $once = false) => $inContact(static function (\stdClass $two) use ($via, $name, $once): array {
        $two->made = $two->receiver->scopeNew('stue');
        if ($via === null) {
            $two->card = $two->receiver->scopeCard('stue', $name, null, null, $once);
        } else {
            $text = Cards::text($two->made['address'], $two->receiver->keys->public, time() + 3600, $name, $via);
            $two->card = ['card' => $text, 'proof' => Cards::proof($two->receiver->keys, $text)];
        }

        return $two->sender->pokeSend(null, null, null, null, null, 3600, null, $two->card['card'], $two->card['proof']);
    });
    $two = $carded();
    $two->receiver->partnerAdd('gamle-ola', $two->sender->keys->public);
    [$first, $second, $right] = $through($two, [null, null]);
    $check($right && $first['contact']['pair']['name'] === 'stue-tv' && $second['contact']['pair'] === $view('done', 'them', ['you' => 'yes', 'they' => 'yes', 'name' => 'gamle-ola'])
        && $names($two->sender) === ['stue-tv'] && $names($two->receiver) === ['gamle-ola'], 'the card names the partner when the owner gives no name, and a partner keeps the name it has', json_encode([$first['contact']['pair'], $second['contact']['pair']]));

    // The local network is a medium this process has a transport for, in both homes: its add-on is enabled by the
    // environment, and nothing of it is started by a pairing.
    $savedAddons = getenv('AAMIO_ADDONS');
    putenv('AAMIO_ADDONS=' . dirname(__DIR__) . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'lan');
    Addons::reset();
    try {
        $two = $carded(['lan:192.0.2.7:47474', 'internet'], null);
        $viaShown = $two->sender->contactList()[0]['via'];
        [, $second, $right] = $through($two);
        $told = $notes($two->sender, 'pair_done');
        [$theirs, $ours] = [$two->sender->transportService()->config, $two->receiver->transportService()->config];
        $check($right && $viaShown === ['lan:192.0.2.7:47474', 'internet'] && $kept($two->sender, $two->postId)['via'] === ['lan'] && $kept($two->receiver, $two->postId)['via'] === ['lan']
            && $kept($two->receiver, $two->postId)['their_via'] === ['lan'] && $second['contact']['pair']['bound'] === 'lan'
            && $second['note'] === 'ola is your partner now, in the address book, bound to lan: messages to them go over it, and aamio transport unbind takes that back. The contact ends at its time, and the partner stays.'
            && ($told[0]['what'] ?? null) === 'The contact ' . $two->postId . ' is your partner now, as kari in the address book, bound to lan: messages to them go over it, and aamio transport unbind takes that back.',
            'the medium the card named is bound when both machines have a transport for it', json_encode([$second, $told]));
        $check($theirs->routes($two->receiver->keys->public) === [['transport' => 'lan', 'profile' => 'sealed']] && $ours->routes($two->sender->keys->public) === [['transport' => 'lan', 'profile' => 'sealed']]
            && ($theirs->addresses()[$two->receiver->keys->public]['lan']['address'] ?? null) === 'lan:192.0.2.7:47474' && !array_key_exists($two->sender->keys->public, $ours->addresses())
            && $kept($two->sender, $two->postId)['bound'] === 'lan' && $two->sender->pokeList()['contacts'][0]['pair']['bound'] === 'lan',
            'the one who knocked has where the card said its owner is reached, and the other side learns it from the first envelope that comes');

        $two = $carded(['bt:00:00:5E:00:53:01'], null);
        [, $second, $right] = $through($two);
        $check($right && $kept($two->sender, $two->postId)['via'] === [] && $second['contact']['pair']['bound'] === null && $two->sender->transportService()->config->bindings() === []
            && $two->receiver->transportService()->config->bindings() === [] && $names($two->sender) === ['kari'] && $names($two->receiver) === ['ola'],
            'a medium this machine has no transport for is not bound, and the partners go over the internet');

        $two = $carded(['lan'], null);
        $blocked = $two->receiver->home . DIRECTORY_SEPARATOR . 'transports';
        @mkdir($blocked, 0700, true);
        mkdir($blocked . DIRECTORY_SEPARATOR . 'bindings.json.tmp');
        [, $second, $right] = $through($two);
        $told = $notes($two->receiver, 'pair_done');
        rmdir($blocked . DIRECTORY_SEPARATOR . 'bindings.json.tmp');
        $check($right && $second['contact']['pair']['state'] === 'done' && $second['contact']['pair']['bound'] === null && $names($two->receiver) === ['ola']
            && str_starts_with($told[0]['what'] ?? '', 'The contact ' . $two->postId . ' is your partner now, as ola in the address book. ola could not be bound to lan (')
            && str_ends_with($told[0]['what'], '), so messages to them go over the internet: aamio transport bind ola lan binds it by hand.'),
            'a transport that cannot be bound costs the binding and never the partner', json_encode($told));
    } finally {
        $savedAddons === false ? putenv('AAMIO_ADDONS') : putenv('AAMIO_ADDONS=' . $savedAddons);
        Addons::reset();
    }

    // ------------------------------------------------------------------------------- steps that are not what they should be
    $two = $inContact();
    [$knocker, $otherSide, $postId] = [$two->sender, $two->receiver, $two->postId];
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'commit', 'commit' => Pair::commitment($postId, $otherSide->keys->public, $knocker->keys->public, str_repeat('11', 16))]);
    $went = [$taken($knocker), $knocker->pokePair($postId)['did']];
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'reveal', 'number' => str_repeat('22', 16)]);
    $came = $steps($knocker);
    $held = $kept($knocker, $postId);
    $check($went === [['asked'], 'joined'] && array_column($came, 'taken') === ['mismatch']
        && $came[0]['note'] === 'The number they showed is not the one they locked at the start, so the pairing is over and nobody is added. This contact takes no new one.'
        && [$held['state'], $held['why'], $held['code'], $held['theirs']] === ['over', 'reveal_mismatch', null, null] && count($notes($knocker, 'pair_over')) === 1
        && str_starts_with($knocker->pokePair($postId)['note'], 'The number they showed is not the one they locked at the start, so the pairing is over and nobody was added.'),
        'a number that is not the one locked ends the pairing, and nobody is added', json_encode($came));
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'reveal', 'number' => str_repeat('11', 16)]);
    $check($taken($knocker) === ['over'] && $kept($knocker, $postId)['state'] === 'over' && $knocker->partnerList() === [], 'and the number it did lock comes too late');

    $two = $inContact();
    [$knocker, $otherSide, $postId] = [$two->sender, $two->receiver, $two->postId];
    $commit = Pair::commitment($postId, $otherSide->keys->public, $knocker->keys->public, str_repeat('11', 16));
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'commit', 'commit' => $commit]);
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'commit', 'commit' => $commit]);
    $twice = $steps($knocker);
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'commit', 'commit' => str_repeat('ab', 32)]);
    $check(array_column($twice, 'taken') === ['asked', 'same'] && $twice[1]['note'] === 'This step came before, and changes nothing.' && $taken($knocker) === ['changed']
        && $kept($knocker, $postId)['why'] === 'changed' && count($notes($knocker, 'pair_over')) === 1, 'a commitment sent again changes nothing, and another one ends the pairing', json_encode($twice));
    $two = $inContact();
    [$knocker, $postId] = [$two->sender, $two->postId];
    $knocker->pokePair($postId);
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'number', 'number' => str_repeat('33', 16)]);
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'number', 'number' => str_repeat('33', 16)]);
    $twice = [$taken($knocker), $kept($knocker, $postId)['theirs']];
    $stepFrom($two, 'receiver', ['id' => $postId, 'step' => 'number', 'number' => str_repeat('44', 16)]);
    $check($twice === [['answered', 'same'], str_repeat('33', 16)] && $taken($knocker) === ['changed'] && $kept($knocker, $postId)['state'] === 'over'
        && str_starts_with($knocker->pokePair($postId)['note'], 'They sent a step again with other content than the first time'), 'and whoever started takes the first number, and a second one that differs ends it');

    $two = $inContact();
    [$knocker, $postId] = [$two->sender, $two->postId];
    foreach ([['step' => 'number', 'number' => str_repeat('33', 16)], ['step' => 'reveal', 'number' => str_repeat('33', 16)], ['step' => 'yes', 'via' => []], ['step' => 'no']] as $step) {
        $stepFrom($two, 'receiver', ['id' => $postId] + $step);
    }
    $none = [$taken($knocker), array_key_exists('pair', $onDisk($knocker)['contacts'][0])];
    $knocker->pokePair($postId);
    foreach ([['step' => 'reveal', 'number' => str_repeat('33', 16)], ['step' => 'yes', 'via' => []]] as $step) {
        $stepFrom($two, 'receiver', ['id' => $postId] + $step);
    }
    $came = $steps($knocker);
    $check($none === [['unexpected', 'unexpected', 'unexpected', 'unexpected'], false] && array_column($came, 'taken') === ['unexpected', 'unexpected']
        && $came[0]['note'] === 'This step cannot follow where the pairing stands here, so it changes nothing.' && $kept($knocker, $postId)['state'] === 'invited' && $kept($knocker, $postId)['heard'] === null,
        'a step that cannot follow changes nothing: only a commitment begins a pairing, and a yes before this side\'s number is out is a yes to nothing', json_encode([$none, $came]));

    $two = $inContact();
    [$knocker, $otherSide, $postId, $w] = [$two->sender, $two->receiver, $two->postId, $two->sent['inbox']];
    $commit = Pair::commitment($postId, $otherSide->keys->public, $knocker->keys->public, str_repeat('11', 16));
    $stranger = $open($home('stranger'), $two->clock);
    $write = static function (Runtime $from, mixed $pairing, bool $sealed = true) use ($w, $knocker): void {
        $text = Codec::json(['data' => ['aamio_pair' => $pairing]]);
        $from->client->send($w, $sealed ? $from->keys->seal($knocker->keys->public, $text) : $text, true, null);
    };
    $write($stranger, ['v' => 1, 'id' => $postId, 'step' => 'commit', 'commit' => $commit]);
    $write($otherSide, ['v' => 1, 'id' => str_repeat('a', 20), 'step' => 'commit', 'commit' => $commit]);
    $write($otherSide, ['v' => 2, 'id' => $postId, 'step' => 'commit', 'commit' => $commit]);
    $write($otherSide, 'commit');
    $write($otherSide, ['v' => 1, 'id' => $postId, 'step' => 'commit', 'commit' => 'zz']);
    $write($otherSide, ['v' => 1, 'id' => $postId, 'step' => 'commit', 'commit' => $commit], false);
    $came = $steps($knocker);
    $check($came === [
        ['id' => $postId, 'step' => 'commit', 'taken' => 'not_the_contact', 'note' => 'It is not from the key the contact it names is with, so it changes nothing.'],
        ['id' => str_repeat('a', 20), 'step' => 'commit', 'taken' => 'no_contact', 'note' => 'It names no live contact of this home, so it changes nothing.'],
        ['id' => $postId, 'step' => 'commit', 'taken' => 'not_read', 'note' => 'Not a step of a pairing this version reads (not_this_version), so it changes nothing.'],
        ['id' => null, 'step' => null, 'taken' => 'not_read', 'note' => 'Not a step of a pairing this version reads (not_an_object), so it changes nothing.'],
        ['id' => $postId, 'step' => 'commit', 'taken' => 'not_read', 'note' => 'Not a step of a pairing this version reads (invalid_commit), so it changes nothing.'],
        ['id' => $postId, 'step' => 'commit', 'taken' => 'not_sealed', 'note' => 'A step of a pairing is taken only sealed, and this one was not, so it changes nothing.'],
    ] && !array_key_exists('pair', $onDisk($knocker)['contacts'][0]) && $notes($knocker, 'pair_asked') === [], 'only a sealed step from the contact\'s key for a live contact is taken', json_encode($came));
    $envelope = $otherSide->keys->seal($knocker->keys->public, Codec::json(['data' => ['aamio_pair' => ['v' => 1, 'id' => $postId, 'step' => 'commit', 'commit' => $commit]]]));
    $otherSide->client->send($w, $envelope, true, null);
    $otherSide->client->send($w, $envelope, true, null);
    $came = $steps($knocker);
    $check(array_column($came, 'taken') === ['asked', 'replay'] && $came[1]['note'] === 'These bytes came before, so they change nothing.', 'and the same bytes twice are one step: the second is a replay', json_encode($came));

    // ------------------------------------------------------------------------------------------------- the contact ends
    $two = $toTheCode();
    $yes = $two->sender->pokePair($two->postId, $two->code, 'kari')['did'];
    $pass($two->clock, 3600);
    $check($yes === 'said_yes' && $taken($two->receiver) === ['no_contact'] && $refused(static fn () => $two->receiver->pokePair($two->postId, $two->code, 'ola')) === 'contact_not_found'
        && $refused(static fn () => $two->sender->pokePair($two->postId)) === 'contact_not_found' && $two->sender->partnerList() === [] && $two->receiver->partnerList() === []
        && $onDisk($two->sender) === ['version' => 1, 'contacts' => []] && $onDisk($two->receiver) === ['version' => 1, 'contacts' => []],
        'when the contact ends its pairing ends with it: nobody is added, and nothing is left of the numbers');

    // --------------------------------------------------------------------------------------- every step another process
    $two = $inContact();
    $postId = $two->postId;
    $went = [];
    $two->sender->pokePair($postId);
    $restarted($two, 'sender');
    $went[] = $taken($two->receiver);
    $restarted($two, 'receiver');
    $went[] = $two->receiver->pokePair($postId)['did'];
    $restarted($two, 'receiver');
    $went[] = $taken($two->sender);
    $restarted($two, 'sender');
    $digits = $two->sender->pokePair($postId)['contact']['pair']['code'];
    $restarted($two, 'sender');
    $went[] = $two->sender->pokePair($postId)['contact']['pair']['code'] === $digits;
    $went[] = $taken($two->receiver);
    $restarted($two, 'receiver');
    $went[] = $two->sender->pokePair($postId, $digits, 'kari')['did'];
    $restarted($two, 'sender');
    $went[] = $taken($two->receiver);
    $restarted($two, 'receiver');
    $went[] = $two->receiver->pokePair($postId, $digits, 'ola')['contact']['pair']['state'];
    $went[] = $taken($two->sender);
    $restarted($two, 'sender');
    $check($went === [['asked'], 'joined', ['answered'], true, ['code'], 'said_yes', ['heard_yes'], 'done', ['agreed']] && $names($two->sender) === ['kari']
        && $two->sender->pokeList()['contacts'][0]['pair']['state'] === 'done', 'every step can be the work of another process, and the next one shows the same six digits', json_encode($went));

    // -------------------------------------------------------------------------------- what cannot be written, or sent
    $two = $inContact();
    [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
    $blocked = $sender->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp';
    mkdir($blocked);
    $unsaved = $refusal(static fn () => $sender->pokePair($postId));
    $check($code($unsaved) === 'not_saved' && str_contains($unsaved->getMessage(), 'so nothing was sent and the pairing is as it was') && $steps($receiver) === []
        && !array_key_exists('pair', $onDisk($sender)['contacts'][0]) && !array_key_exists('pair', $sender->contactList()[0]),
        'a pairing that cannot be written down is not begun, and nothing is sent', $unsaved?->getMessage() ?? '');
    rmdir($blocked);
    $began = [$sender->pokePair($postId)['did'], $taken($receiver)];
    mkdir($receiver->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $stepFrom($two, 'sender', ['id' => $postId, 'step' => 'no']);
    // Not taken: the read stops before it and says why, and the next read takes it, of this process or the next. Taken in
    // memory alone, it was lost to the next process, since its bytes were a replay from then on (a review of 12
    // December 2026).
    $held = [$taken($receiver), $receiver->contactList()[0]['pair']['state'], count($notes($receiver, 'contact_unsaved')), $taken($receiver)];
    rmdir($receiver->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $receiver = $restarted($two, 'receiver');
    $check($began === ['asked', ['asked']] && $held === [[], 'asked', 1, []] && $taken($receiver) === ['refused'] && $receiver->contactList()[0]['pair']['state'] === 'over',
        'and a step of the other side\'s that cannot be written down is not taken: the read stops before it, says why, and the next read takes it', json_encode($held));

    $two = $inContact();
    [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
    $fake->lost = true;
    $failed = $refusal(static fn () => $sender->pokePair($postId));
    $fake->lost = false;
    $held = $kept($sender, $postId);
    $state = $sender->pokeList()['contacts'][0]['pair']['state'];
    $again = $sender->pokePair($postId);
    $came = $taken($receiver);
    $check($failed instanceof \Aamio\SendFailed && $held['state'] === 'invited' && $held['out'] === ['step' => 'commit', 'id' => $failed->messageId] && $state === 'invited'
        && $again['did'] === 'sent_again' && !array_key_exists('outbox', $again) && $kept($sender, $postId)['commit'] === $held['commit'] && $kept($sender, $postId)['out']['id'] === $failed->messageId
        && in_array($came, [['asked'], ['asked', 'replay']], true) && $sender->pokePair($postId)['did'] === 'nothing' && Runtime::outboxOutcome($sender->outbox[$failed->messageId]) === 'delivered',
        'a step whose answer was lost goes again at the next poke pair as the same bytes, no second commitment is made, and the other side takes it once', json_encode([$again, $came]));

    // A step sent before its id was written back: as when the process ended between the send and the write. The next
    // call made a second envelope for the same step (a review of 12 December 2026).
    $two = $inContact();
    [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
    $sender->pokePair($postId);
    $taken($receiver);
    $path = $sender->home . DIRECTORY_SEPARATOR . 'contacts.json';
    $file = $onDisk($sender);
    $held = $file['contacts'][0]['pair'];
    $file['contacts'][0]['pair']['out'] = ['step' => 'commit', 'id' => null];
    $sender->close();
    file_put_contents($path, json_encode($file));
    $two->sender = $sender = $open($sender->home, $two->clock);
    $again = $sender->pokePair($postId);
    $came = $steps($receiver);
    $sends = count(array_filter($sender->outbox, static fn (mixed $one): bool => is_array($one) && ($one['pair_id'] ?? null) === $postId));
    $check($again['did'] === 'nothing' && $came === [] && $sends === 1 && $kept($sender, $postId)['out']['id'] === $held['out']['id'] && $kept($sender, $postId)['commit'] === $held['commit'],
        'a step sent before its id was written back is found by what it is, and not sent twice', json_encode([$again['did'], $came, $kept($sender, $postId)['out']]));

    // ------------------------------------------------------------------------------------ the partner, when it is written
    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $sender->pokePair($postId, $digits, 'kari');
    $heard = $taken($receiver);
    $blocked = $receiver->home . DIRECTORY_SEPARATOR . 'partners.json.tmp';
    mkdir($blocked);
    $said = $receiver->pokePair($postId, $digits, 'ola');
    $told = $notes($receiver, 'pair_not_finished');
    $check($heard === ['heard_yes'] && $said['did'] === 'said_yes' && $said['contact']['pair']['state'] === 'agreed' && $receiver->partnerList() === []
        && $said['note'] === 'Both of you have said yes, and ola is written as your partner at the next read, or at aamio poke pair ' . $postId . '.'
        && str_starts_with($told[0]['what'] ?? '', 'Both of you have said yes in the pairing with the contact ' . $postId . ', and the partner could not be written: ')
        && str_ends_with($told[0]['what'], 'aamio poke pair ' . $postId . ' tries again while the contact lives; aamio partner add NAME KEY adds them by hand.'),
        'a partner that could not be written is said, and the pairing waits', json_encode([$said, $told]));
    rmdir($blocked);
    $check($receiver->pokePair($postId)['contact']['pair']['state'] === 'done' && $names($receiver) === ['ola'] && $taken($sender) === ['agreed'] && $names($sender) === ['kari'], 'and is written by the next finish');

    // This side's yes that did not leave the machine: the outbox cannot be written, so nothing is sent.
    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $sender->pokePair($postId, $digits, 'kari');
    $heard = $taken($receiver);
    $blocked = $receiver->home . DIRECTORY_SEPARATOR . 'outbox.json.tmp';
    mkdir($blocked);
    $stopped = $refusal(static fn () => $receiver->pokePair($postId, $digits, 'ola'));
    $held = $kept($receiver, $postId);
    $quiet = [$taken($receiver), $receiver->partnerList(), $kept($receiver, $postId)['state'], $taken($sender), $sender->partnerList()];
    rmdir($blocked);
    $check($heard === ['heard_yes'] && $stopped !== null && [$held['state'], $held['said'], $held['out']] === ['agreed', 'yes', ['step' => 'yes', 'id' => null]]
        && $quiet === [[], [], 'agreed', [], []], 'the partner is not written before this side\'s yes has left, by a read either', json_encode([$stopped?->getMessage(), $held, $quiet]));
    $receiver = $restarted($two, 'receiver');
    $other2 = [$taken($receiver), $receiver->partnerList(), $receiver->pokeList()['contacts'][0]['pair']['state']];
    $again = $receiver->pokePair($postId);
    $check($other2 === [[], [], 'agreed'] && $again['did'] === 'sent_again' && $again['contact']['pair']['state'] === 'done' && $names($receiver) === ['ola']
        && $kept($receiver, $postId)['out']['id'] !== null && $taken($sender) === ['agreed'] && $names($sender) === ['kari'],
        'nor by another process: the yes goes at the next call, and both become partners', json_encode([$other2, $again]));

    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $receiver->pokePair($postId, $digits, 'ola');
    $sender->pokePair($postId, $digits, 'kari');
    $receiver->partnerAdd('naboen', $sender->keys->public);
    $receiver->partnerAdd('ola', Keys::generate()->public);
    $got = $taken($receiver);
    $called = $names($receiver);
    sort($called);
    $check($got === ['agreed'] && $called === ['naboen', 'ola'] && $kept($receiver, $postId)['name'] === 'naboen' && $receiver->partnerByKey($sender->keys->public)['name'] === 'naboen',
        'a partner added by hand meanwhile keeps the name the owner gave it, and takes nobody\'s');

    // --------------------------------------------------------------------------------------- a door for one invitation
    $two = $carded(null, 'stue-tv', true);
    $card = $two->card;
    $door = [$two->receiver->scopeList(), $two->receiver->pokeList()['doors']];
    $scopes = json_decode((string) file_get_contents($two->receiver->home . DIRECTORY_SEPARATOR . 'scopes.json'), true);
    $check(($card['once'] ?? null) === true && $card['door_until'] === $card['expires_at'] + 3600 && array_keys($card) === ['scope', 'card', 'proof', 'key', 'bytes', 'expires_at', 'once', 'door_until', 'note']
        && str_ends_with($card['note'], 'The scope is a door for this one invitation: every need in it is a poke for you, and it is taken out of this home, with its key, '
            . 'when a pairing has been done through it, or an hour after the card has ended.') && array_column($door[0], 'name') === ['stue'] && $door[1] === ['stue'] && ($scopes[0]['once'] ?? null) === $card['expires_at'],
        'a scope whose card is made for one invitation is a door from the card on', json_encode($card));
    // The door of another invitation, which nobody has knocked on.
    $two->receiver->scopeNew('kontor');
    $both = [$two->receiver->scopeCard('kontor', null, null, null, true)['once'] ?? null, $two->receiver->pokeList()['doors']];
    [, , $right] = $through($two);
    $check($right && $both === [true, ['stue', 'kontor']] && array_column($two->receiver->scopeList(), 'name') === ['kontor'] && $two->receiver->pokeList()['doors'] === ['kontor'] && !str_contains((string) file_get_contents($two->receiver->home . DIRECTORY_SEPARATOR . 'scopes.json'), 'stue')
        && $names($two->receiver) === ['ola'], 'and it is taken out, with its key, when a pairing is done through it, while the door of another invitation stays');

    $clock = (object) ['wall' => 1797000000, 'steady' => 5000.0, 'boot' => 'boot-1'];
    $owner = $open($home('doors'), $clock);
    foreach (['stue', 'kontor', 'verksted'] as $scope) {
        $owner->scopeNew($scope);
    }
    $now = time();
    $card = $owner->scopeCard('stue', null, 600, null, true);
    $plain = $owner->scopeCard('kontor', null, 600);
    $later = $owner->scopeCard('stue', null, 60, null, true);
    $check(abs($card['expires_at'] - ($now + 600)) <= 2 && $card['door_until'] === $card['expires_at'] + 3600 && !array_key_exists('once', $plain) && !array_key_exists('door_until', $plain)
        && array_keys($plain) === ['scope', 'card', 'proof', 'key', 'bytes', 'expires_at', 'note'] && $later['door_until'] === $card['door_until'],
        'a card that is not for one invitation says nothing of it, and of two cards for a door the later end counts', json_encode([$card['door_until'], $later['door_until']]));
    // The card's end as an earlier moment would have left it: what a home holds an hour and more after it.
    $path = $owner->home . DIRECTORY_SEPARATOR . 'scopes.json';
    $ended = static function (int $ago) use (&$owner, $open, $clock, $path): void {
        $home = $owner->home;
        $owner->close();
        $scopes = json_decode((string) file_get_contents($path), true);
        foreach ($scopes as $i => $scope) {
            if (($scope['name'] ?? null) === 'stue') {
                $scopes[$i]['once'] = time() - $ago;
            }
        }
        file_put_contents($path, json_encode($scopes));
        $owner = $open($home, $clock);
    };
    $ended(3500);
    $still = [$owner->pokeList()['doors'], array_column($owner->scopeList(), 'name')];
    $ended(3700);
    $gone = [$owner->pokeList()['doors'], array_column($owner->scopeList(), 'name')];
    sort($still[1]);
    sort($gone[1]);
    $check($still === [['stue'], ['kontor', 'stue', 'verksted']] && $gone === [[], ['kontor', 'verksted']], 'a door made for one invitation goes an hour after its card has ended, and no sooner', json_encode([$still, $gone]));
    $check($refused(static fn () => $owner->scopeCard('kontor', null, null, null, 'yes')) === 'invalid_once' && $refused(static fn () => $owner->scopeCard('kontor', null, null, null, 1)) === 'invalid_once',
        'and once is true or false');
    // A door that stays is not made a door for one invitation: the first pairing through it would take it out, with its key.
    $owner->pokeDoor('kontor');
    $stopped = $refusal(static fn () => $owner->scopeCard('kontor', null, null, null, true));
    $check($code($stopped) === 'scope_is_a_door' && $stopped->getMessage() === 'kontor is a door already, one that stays, and a door for one invitation is taken out of this home, with its key, when the invitation is over. Make a scope for the invitation with aamio scope new NAME (aamio_scope_new), and its card with aamio scope card NAME --once'
        && !array_key_exists('once', $owner->scopeCard('kontor')) && $owner->pokeList()['doors'] === ['kontor']
        && $owner->scopeCard('verksted', null, null, null, true)['once'] === true && $owner->scopeCard('verksted', null, null, null, true)['once'] === true && $owner->pokeList()['doors'] === ['kontor', 'verksted'],
        'a door that stays is not made a door for one invitation, and one that is gets a card more', $stopped?->getMessage() ?? '');

    // --------------------------------------------------------------------------------------------- a new partner's name
    $book = $open($home('book'), $clock);
    [$first, $second, $replaced] = [Keys::generate()->public, Keys::generate()->public, Keys::generate()->public];
    $wrongs = [];
    foreach (['Ola Nordmann', str_repeat('x', 33), '-ola', 'ola!', "o'hara"] as $bad) {
        $said = $refusal(static fn () => $book->partnerAdd($bad, $first));
        if ($code($said) !== 'invalid_name' || $said->getMessage() !== $newName || $book->partnerList() !== []) {
            $wrongs[] = $bad;
        }
    }
    $check($wrongs === [], 'a new partner\'s name is held to 32 letters, digits, dots, dashes and underscores, on the command line as over MCP', implode(', ', $wrongs));
    // As an earlier version wrote it: a name with a space, and one of 64 characters.
    $bookHome = $book->home;
    $book->close();
    file_put_contents($bookHome . DIRECTORY_SEPARATOR . 'partners.json', json_encode([['name' => 'Ola Nordmann', 'key' => $first], ['name' => str_repeat('x', 64), 'key' => $second]]));
    $book = $open($bookHome, $clock);
    $again = $book->partnerAdd('Ola Nordmann', $replaced)['partner'];
    $check($again === 'Ola Nordmann' && array_column($book->partnerList(), 'key', 'name') === [str_repeat('x', 64) => $second, 'Ola Nordmann' => $replaced]
        && $refused(static fn () => $book->partnerAdd('ola nordmann', Keys::generate()->public)) === 'invalid_name' && $book->partnerRemove('Ola Nordmann')['known'] === true
        && $refused(static fn () => $book->partnerAdd('Ola Nordmann', $first)) === 'invalid_name' && $book->partnerAdd("K\u{e5}re", $first)['partner'] === "K\u{e5}re",
        'a name that is in the address book already stays as it is, and once it has left it is a new name', json_encode($book->partnerList()));

    // ------------------------------------------------------------------------------------------------------ over MCP
    $plain = static fn (mixed $value): mixed => json_decode((string) json_encode($value), true);
    $form = ['elicitation' => ['form' => new \stdClass()]];
    $request = static fn (array $params, mixed $capabilities, int $id = 1): array => ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call',
        'params' => $params + ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'check', 'version' => '1'], 'io.modelcontextprotocol/clientCapabilities' => $capabilities]]];
    // One call as a client of 2026-07-28 makes it: what it answered.
    // The server of a home is one for as long as the home is open here: a question is answered to the server that asked it.
    $servers = [];
    $mcp = static function (Runtime $runtime, array $arguments, mixed $capabilities = null, array $more = []) use ($request, $form, $plain, &$servers): array {
        $server = $servers[spl_object_id($runtime)] ??= new McpServer($runtime);

        return $plain($server->handle($request(['name' => 'aamio_poke_pair', 'arguments' => $arguments] + $more, $capabilities ?? $form))['result'] ?? []);
    };
    // A call, and the call made again with what the user answered to the question it came back with.
    $answered = static function (Runtime $runtime, array $arguments, array $answer) use ($mcp): array {
        $asked = $mcp($runtime, $arguments);
        $done = $mcp($runtime, $arguments, null, ['inputResponses' => [McpServer::PAIR_QUESTION => $answer], 'requestState' => $asked['requestState'] ?? null]);

        return [$done['isError'] ?? null, $done['structuredContent'] ?? [], $asked];
    };

    $two = $inContact();
    [$knocker, $answerer, $postId] = [$two->sender, $two->receiver, $two->postId];
    $said = $mcp($knocker, ['id' => $postId]);
    $check(($said['resultType'] ?? null) === 'complete' && $said['isError'] === false && $said['structuredContent']['did'] === 'asked' && $said['structuredContent']['contact']['pair']['state'] === 'invited'
        && $said['structuredContent']['note'] === 'You asked to become partners. Nothing more happens until they join: a read brings their number in, and aamio_poke_pair with id ' . $postId . ' then shows the six digits.',
        'over MCP a step is the model\'s call, and asks the user nothing', json_encode($said));
    $went = [$taken($answerer), $mcp($answerer, ['id' => $postId])['structuredContent']['did'], $taken($knocker)];
    $asked = $mcp($knocker, ['id' => $postId, 'name' => 'kari']);
    $digits = $kept($knocker, $postId)['code'];
    $question = $asked['inputRequests'][McpServer::PAIR_QUESTION] ?? [];
    $keys = array_keys($asked);
    sort($keys);
    $check($went === [['asked'], 'joined', ['answered']] && ($asked['resultType'] ?? null) === 'input_required' && $keys === ['inputRequests', 'requestState', 'resultType']
        && ($question['method'] ?? null) === 'elicitation/create' && ($question['params']['mode'] ?? null) === 'form'
        && $question['params']['requestedSchema'] === ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'title' => 'The six digits the other side shows',
            'description' => 'six digits, as the other side shows them', 'minLength' => 6, 'maxLength' => 7]], 'required' => ['code']]
        && str_starts_with($question['params']['message'], 'Your agent asks to make the contact ' . $postId . ', the key with prefix ' . $answerer->keys->hashPrefix . ', your aamio partner under the name kari.')
        && str_contains($question['params']['message'], 'This side shows the six digits ' . $digits . '.') && str_contains($question['params']['message'], 'never from this agent or in a message')
        && $kept($knocker, $postId)['said'] === null && $knocker->partnerList() === [],
        'when the digits are known the call comes back with a question: it shows this side\'s and asks for the other side\'s, and nothing is said by asking', json_encode($asked));
    [$wrong, $told] = $answered($knocker, ['id' => $postId, 'name' => 'kari'], ['action' => 'accept', 'content' => ['code' => $other($digits)]]);
    $check($wrong === true && ($told['error_code'] ?? null) === 'pair_code_differs' && $told['error'] === 'the digits the user gave are not the six this side shows, so nothing was said' && $kept($knocker, $postId)['said'] === null,
        'digits the user gives that are not this side\'s say nothing');
    [$wrong, $told] = $answered($knocker, ['id' => $postId, 'name' => 'kari'], ['action' => 'accept', 'content' => ['code' => substr($digits, 0, 3) . ' ' . substr($digits, 3)]]);
    // The yes is said once: while theirs is awaited, the call made again asks nothing.
    $waits = $mcp($knocker, ['id' => $postId, 'name' => 'kari']);
    $heard = $taken($answerer);
    [$wrong2, $told2] = $answered($answerer, ['id' => $postId, 'name' => 'ola'], ['action' => 'accept', 'content' => ['code' => $digits]]);
    $last = $taken($knocker);
    $after = $mcp($knocker, ['id' => $postId, 'name' => 'kari']);
    $check($wrong === false && $told['did'] === 'said_yes' && $told['contact']['pair']['you'] === 'yes' && ($waits['resultType'] ?? null) === 'complete' && $waits['structuredContent']['did'] === 'nothing'
        && $waits['structuredContent']['contact']['pair']['you'] === 'yes' && $heard === ['code', 'heard_yes'] && $wrong2 === false && $told2['contact']['pair']['state'] === 'done'
        && $names($answerer) === ['ola'] && $last === ['agreed'] && $names($knocker) === ['kari'] && ($after['resultType'] ?? null) === 'complete' && $after['structuredContent']['did'] === 'nothing'
        && $after['structuredContent']['contact']['pair']['state'] === 'done', 'the user\'s digits are the user\'s yes, and when the yes is said the call made again asks nothing', json_encode([$told, $told2]));

    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $wrongs = [];
    foreach ([['code' => $digits], ['refuse' => true], ['yes' => true], ['code' => $digits, 'name' => 'kari']] as $given) {
        $said = $mcp($sender, ['id' => $postId] + $given);
        $extra = array_values(array_diff(array_keys($given), ['name']));
        sort($extra);
        if (($said['isError'] ?? null) !== true || ($said['structuredContent']['given'] ?? null) !== $extra || !str_starts_with($said['structuredContent']['error'] ?? '', 'aamio_poke_pair takes an id and a name and nothing else, and was given ')
            || !str_contains($said['structuredContent']['fix'] ?? '', 'come from the user, in the question this server puts to them, never from the conversation')) {
            $wrongs[] = json_encode($given);
        }
    }
    foreach (['Ola Nordmann', str_repeat('x', 33), 7, ''] as $bad) {
        $said = $mcp($sender, ['id' => $postId, 'name' => $bad])['structuredContent'] ?? [];
        if (!str_starts_with($said['error'] ?? '', 'name must be 1 to 32 letters') || ($said['given'] ?? null) !== $bad) {
            $wrongs[] = json_encode($bad);
        }
    }
    $tool = $plain(array_column(McpServer::coreTools(), null, 'name')['aamio_poke_pair'] ?? []);
    $check($wrongs === [] && $kept($sender, $postId)['said'] === null && ($mcp($sender, ['name' => 'kari'])['structuredContent']['error_code'] ?? null) === 'invalid_pair'
        && array_keys($tool['inputSchema']['properties'] ?? []) === ['id', 'name'] && ($tool['inputSchema']['required'] ?? null) === ['id'] && ($tool['annotations']['readOnlyHint'] ?? null) === false
        && ($tool['annotations']['destructiveHint'] ?? null) === true && str_contains($tool['description'] ?? '', 'this tool takes no digits, no yes and no no from you'),
        'over MCP no digits, no yes and no no are taken from the model', implode('; ', $wrongs));
    [$wrong, $said] = $answered($sender, ['id' => $postId, 'name' => 'kari'], ['action' => 'cancel']);
    $check($wrong === false && ($said['action'] ?? null) === 'cancel' && $said['contact']['pair']['state'] === 'code' && $said['contact']['pair']['you'] === null
        && $said['note'] === 'The user closed the question without answering, so nothing was said. Call aamio_poke_pair again when they are ready, while the contact lives.' && $steps($receiver) === [],
        'closing the question says nothing', json_encode($said));
    $wrongs = [];
    foreach ([['action' => 'accept', 'content' => ['code' => '12345']], ['action' => 'accept', 'content' => new \stdClass()], ['action' => 'accept', 'content' => ['code' => 123456]]] as $answer) {
        [$wrong, $said] = $answered($sender, ['id' => $postId, 'name' => 'kari'], $answer);
        if ($wrong !== true || ($said['error'] ?? null) !== 'what the user gave is not six digits, so nothing was said' || $kept($sender, $postId)['said'] !== null) {
            $wrongs[] = json_encode($answer);
        }
    }
    [$wrong, $said] = $answered($sender, ['id' => $postId, 'name' => 'kari'], ['action' => 'decline']);
    $got = $taken($receiver);
    $after = $mcp($sender, ['id' => $postId, 'name' => 'kari']);
    $check($wrongs === [] && $wrong === false && ($said['action'] ?? null) === 'decline' && $said['did'] === 'said_no' && $said['contact']['pair']['why'] === 'refused_here' && $got === ['refused']
        && $sender->partnerList() === [] && ($after['resultType'] ?? null) === 'complete' && $after['structuredContent']['contact']['pair']['state'] === 'over',
        'declining is the user\'s no, and a pairing that is over asks the user nothing', implode('; ', $wrongs) . json_encode($said));

    $two = $toTheCode();
    $said = $mcp($two->sender, ['id' => $two->postId, 'name' => 'kari'], new \stdClass());
    $check(($said['isError'] ?? null) === true && $said['structuredContent']['error_code'] === 'no_dialog' && $said['structuredContent']['contact']['pair']['code'] === $two->code
        && $said['structuredContent']['error'] === 'this app did not say it can show the user a form (the elicitation capability of MCP), so the user was not asked and nothing was said for them'
        && str_ends_with($said['structuredContent']['by_hand']['command'], 'poke pair ' . $two->postId . ' --code DIGITS --name kari') && str_contains($said['structuredContent']['by_hand']['command'], $two->sender->home)
        && str_contains($said['structuredContent']['fix'], 'with the six digits the other side shows in place of DIGITS') && $kept($two->sender, $two->postId)['said'] === null,
        'an app that cannot show the question gets the command line\'s way, and nothing is said for the user', json_encode($said));
    $forged = $mcp($two->receiver, ['id' => $two->postId, 'name' => 'ola'], null, ['inputResponses' => [McpServer::PAIR_QUESTION => ['action' => 'accept', 'content' => ['code' => $two->code]]], 'requestState' => 'e30.0000']);
    $nameless = $mcp($two->receiver, ['id' => $two->postId]);
    $check(($forged['isError'] ?? null) === true && $forged['structuredContent']['error_code'] === 'no_dialog' && $kept($two->receiver, $two->postId)['said'] === null
        && ($nameless['resultType'] ?? null) === 'complete' && $nameless['isError'] === true && $nameless['structuredContent']['error_code'] === 'pair_name_needed',
        'an answer with no question of this server\'s is no word of the user\'s, and with no name to call them the user is not asked');
    $two = $inContact();
    $said = $mcp($two->sender, ['id' => $two->postId], new \stdClass());
    $check(($said['isError'] ?? null) === false && $said['structuredContent']['did'] === 'asked' && $kept($two->sender, $two->postId)['state'] === 'invited', 'the steps before the digits need no question, so they are done whatever the app can show');


    // -------------------------------------------------------------------------- the review of 12 December 2026
    $onceOf = static function (Runtime $runtime, string $name): mixed {
        foreach (json_decode((string) file_get_contents($runtime->home . DIRECTORY_SEPARATOR . 'scopes.json'), true) as $one) {
            if (($one['name'] ?? null) === $name) {
                return $one['once'] ?? false;
            }
        }

        return null;
    };
    // A yes that failed on the network kept its outbox id, and the finish took any id for a yes that had left: the
    // partner was written on this side only, and the yes was never sent again.
    foreach (['silent' => false, 'lost' => true, 'breaks' => false, 'refuse' => false] as $failure => $stored) {
        $two = $toTheCode();
        [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
        $a->pokePair($postId, $digits, 'kari');
        $heard = $taken($two->receiver);
        $fake->$failure = true;
        $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
        $fake->$failure = false;
        $b = $restarted($two, 'receiver');
        $taken($b);
        $held = $kept($b, $postId);
        $nobody = $b->partnerList();
        if ($failure === 'refuse') {
            // The other side's address refused it, and will refuse it again: the pairing is over, and nobody is added.
            $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $b->partnerList() === [] && $held['out']['id'] === $failed->messageId
                && [$held['state'], $held['why']] === ['over', 'unreachable'] && $taken($a) === [] && $a->partnerList() === []
                && str_starts_with($b->pokePair($postId)['note'], 'A step from this side could not be delivered: the other side\'s reply address refused it'),
                'a yes the other side\'s address refuses ends the pairing, and nobody is added', json_encode($held));

            continue;
        }
        $waiting = array_values(array_filter($notes($b, 'pair_not_finished'), static fn (array $one): bool => str_contains($one['what'], 'yours has not reached them yet')));
        $before = [$b->pokeList()['contacts'][0]['pair']['state'], $taken($a)];
        $again = $b->pokePair($postId);
        $after = $taken($a);
        $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $nobody === [] && $held['out']['id'] === $failed->messageId && $held['state'] === 'agreed'
            && $waiting !== [] && $before === ['agreed', $stored ? ['agreed'] : []] && $again['did'] === 'sent_again' && $again['contact']['pair']['state'] === 'done'
            && $after === ($stored ? ['replay'] : ['agreed']) && $names($b) === ['ola'] && $names($a) === ['kari'],
            'the partner is written only when this side\'s yes has reached them (' . $failure . ')', json_encode([$waiting, $again['contact']['pair']['state'], $names($b), $names($a), $before, $after]));
    }

    $two = $toTheCode();
    [$a, $b, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $fake->silent = true;
    $failed = $refusal(static fn () => $a->pokePair($postId, $digits, 'kari'));
    $fake->silent = false;
    $said = $a->pokeList()['contacts'][0]['pair'];
    $b->pokePair($postId, $digits, 'ola');
    $came = $steps($a);
    $quiet = $a->partnerList();
    $wanting = $a->pokePair($postId);
    $check($failed instanceof \Aamio\SendFailed && [$said['state'], $said['you']] === ['code', 'yes'] && array_column($came, 'taken') === ['agreed']
        && $came[0]['note'] === 'Both of you have said yes, and yours has not reached them yet: aamio poke pair ' . $postId . ' sends it again, and the partner is written when it has.'
        && $quiet === [] && $wanting['did'] === 'sent_again' && $wanting['contact']['pair']['state'] === 'done' && $names($a) === ['kari'],
        'what is said while this side\'s yes has not reached them, and the yes goes at the next call', json_encode([$came, $wanting['did']]));

    $two = $carded(null, 'stue-tv', true);
    [$a, $postId] = [$two->sender, $two->postId];
    $went = [$a->pokePair($postId)['did'], $taken($two->receiver), $two->receiver->pokePair($postId)['did'], $taken($a)];
    $digits = $a->pokePair($postId)['contact']['pair']['code'];
    $went[] = $taken($two->receiver);
    $a->pokePair($postId, $digits, 'kari');
    $went[] = $taken($two->receiver);
    $fake->silent = true;
    $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
    $fake->silent = false;
    $b = $restarted($two, 'receiver');
    $taken($b);
    $stays = [array_column($b->scopeList(), 'name'), $b->pokeList()['doors'], $b->partnerList()];
    $done = $b->pokePair($postId)['contact']['pair']['state'];
    $check($went === ['asked', ['asked'], 'joined', ['answered'], ['code'], ['heard_yes']] && $failed instanceof \Aamio\SendFailed && $stays === [['stue'], ['stue'], []]
        && $done === 'done' && $taken($a) === ['agreed'] && $b->scopeList() === [] && $b->pokeList()['doors'] === [] && $names($b) === ['ola'],
        'a door for one invitation stays until this side\'s yes has reached them', json_encode([$went, $stays]));

    $two = $carded(null, 'stue-tv', true);
    // The poke ends before the pairing does: a contact outlives the poke it came from.
    $pokesPath = $two->receiver->home . DIRECTORY_SEPARATOR . 'pokes.json';
    $pokesState = json_decode((string) file_get_contents($pokesPath));
    $pokesState->pokes->{$two->postId}->expire_at = time() - 1;
    file_put_contents($pokesPath, json_encode($pokesState));
    // A read of the board writes pokes.json again, and an ended poke goes from it unless a contact lives over it.
    [$readStatus] = $two->receiver->pokes()->readOnce(0);
    $keptPoke = property_exists(json_decode((string) file_get_contents($pokesPath))->pokes, $two->postId);
    [, , $right] = $through($two);
    $right = $right && $readStatus === 200 && $keptPoke;
    $check($right && $two->receiver->scopeList() === [] && $two->receiver->pokeList()['doors'] === [] && $names($two->receiver) === ['ola'],
        'a door for one invitation goes when the pairing is done after its poke has ended', json_encode($two->receiver->pokeList()['doors']));

    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $sender->pokePair($postId, $digits, 'kari');
    $no = $refused(static fn () => $sender->pokePair($postId, null, null, true));
    $heard = $taken($receiver);
    $done = $receiver->pokePair($postId, $digits, 'ola')['contact']['pair']['state'];
    $check($no === 'pair_already_confirmed' && $kept($sender, $postId)['said'] === 'yes' && $heard === ['heard_yes'] && $done === 'done' && $taken($sender) === ['agreed']
        && $names($sender) === ['kari'] && $names($receiver) === ['ola'], 'a no after this side\'s yes is refused, and the pairing goes on', json_encode([$no, $heard]));

    // The other side takes a step from this key as this owner's word: one sent by aamio_send let a model over MCP say the
    // owner's yes, or no, and choose the medium bound.
    $two = $toTheCode();
    [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
    $w = $sender->contactList()[0]['w'];
    $step = ['v' => 1, 'id' => $postId, 'step' => 'yes', 'via' => []];
    $viaMcp = $plain((new McpServer($sender))->dispatch('aamio_send', ['to' => $w, 'text' => 'yes', 'data' => ['aamio_pair' => $step]]) ?? []);
    $check($refused(static fn () => $sender->send($w, 'yes', ['aamio_pair' => $step])) === 'reserved_data' && $refused(static fn () => $sender->boardAnswer($postId, 'yes', ['aamio_pair' => $step])) === 'reserved_data'
        && ($viaMcp['isError'] ?? null) === true && ($viaMcp['structuredContent']['error_code'] ?? null) === 'reserved_data' && $taken($receiver) === [] && $kept($receiver, $postId)['heard'] === null,
        'a step of a pairing goes by poke pair alone: not by send, a board answer or aamio_send', json_encode($viaMcp));

    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $asked = $mcp($sender, ['id' => $postId, 'name' => 'kari']);
    $again = $mcp($sender, ['id' => $postId, 'name' => 'mallory'], null, ['inputResponses' => [McpServer::PAIR_QUESTION => ['action' => 'accept', 'content' => ['code' => $digits]]], 'requestState' => $asked['requestState'] ?? null]);
    $check(($again['resultType'] ?? null) === 'input_required' && str_contains($again['inputRequests'][McpServer::PAIR_QUESTION]['params']['message'] ?? '', 'under the name mallory')
        && $kept($sender, $postId)['said'] === null && $taken($receiver) === [], 'over 2026-07-28 the answer counts for the name the user was shown', json_encode($again));

    $two = $toTheCode();
    [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
    // As an earlier version wrote it: a name of two words, which a shell splits.
    $sender->close();
    file_put_contents($sender->home . DIRECTORY_SEPARATOR . 'partners.json', json_encode([['name' => 'Ola Nordmann', 'key' => $receiver->keys->public]]));
    $sender = $two->sender = $open($sender->home, $two->clock);
    $bare = $mcp($sender, ['id' => $postId], new \stdClass())['structuredContent'] ?? [];
    $named = $mcp($sender, ['id' => $postId, 'name' => 'kari'], new \stdClass())['structuredContent'] ?? [];
    $check(($bare['error_code'] ?? null) === 'no_dialog' && str_ends_with($bare['by_hand']['command'] ?? '', 'poke pair ' . $postId . ' --code DIGITS')
        && str_ends_with($named['by_hand']['command'] ?? '', 'poke pair ' . $postId . ' --code DIGITS --name kari'), 'the command without a form takes the name the address book has', json_encode([$bare['by_hand'] ?? null, $named['by_hand'] ?? null]));

    $two = $toTheCode();
    $nameless = $mcp($two->receiver, ['id' => $two->postId])['structuredContent'] ?? [];
    $check(($nameless['error_code'] ?? null) === 'pair_name_needed' && str_contains($nameless['fix'] ?? '', 'call aamio_poke_pair again with it as name')
        && !str_contains(($nameless['error'] ?? '') . ($nameless['fix'] ?? ''), '--code') && $kept($two->receiver, $two->postId)['said'] === null,
        'over MCP a partner with no name yet is named by the user through the model', json_encode($nameless));

    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $receiver->partnerAdd('Ola', Keys::generate()->public);
    $check($refused(static fn () => $receiver->pokePair($postId, $digits, 'ola')) === 'pair_name_taken' && $kept($receiver, $postId)['said'] === null && $taken($sender) === [],
        'a name that differs from another partner\'s only in case is no yes');

    $two = $toTheCode();
    [$sender, $receiver, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $receiver->pokePair($postId, $digits, 'ola');
    $sender->pokePair($postId, $digits, 'kari');
    $receiver->partnerAdd('naboen', $sender->keys->public);
    $receiver->partnerAdd('OLA', Keys::generate()->public);
    $got = $taken($receiver);
    $called = $names($receiver);
    sort($called);
    $check($got === ['agreed'] && $kept($receiver, $postId)['state'] === 'done' && $called === ['OLA', 'naboen'],
        'a partner added by hand under a name another differs from in case keeps its name', json_encode([$got, $called]));

    // Said in a runtime that knows more letters, a name is not refused by another runtime's older reading of the rule
    // when the partner is written: the other side has written its partner by then.
    $two = $toTheCode();
    [$sender, $postId, $digits] = [$two->sender, $two->postId, $two->code];
    $two->receiver->pokePair($postId, $digits, 'ola');
    $two->receiver->close();
    // As a runtime whose rule takes more than this one's wrote it.
    $path = $two->receiver->home . DIRECTORY_SEPARATOR . 'contacts.json';
    $file = json_decode((string) file_get_contents($path), true);
    foreach ($file['contacts'] as $i => $one) {
        if ($one['id'] === $postId) {
            $file['contacts'][$i]['pair']['name'] = 'ola nordmann';
        }
    }
    file_put_contents($path, json_encode($file));
    $two->receiver = $open($two->receiver->home, $two->clock);
    $sender->pokePair($postId, $digits, 'kari');
    $check($taken($two->receiver) === ['agreed'] && $names($two->receiver) === ['ola nordmann'], 'the finish takes the name the yes was said with', json_encode($names($two->receiver)));

    $owner = $open($home('once-word'), $clock);
    $owner->scopeNew('stue');
    $owner->scopeNew('hall');
    $first = $owner->scopeCard('stue', null, 600, null, true);
    $later = $owner->scopeCard('stue', null, 86400);
    $check(($later['once'] ?? null) === true && $later['door_until'] === $later['expires_at'] + 3600 && $onceOf($owner, 'stue') === $later['expires_at'] && $later['expires_at'] > $first['expires_at']
        && str_ends_with($later['note'], 'when a pairing has been done through it, or an hour after the card has ended.'), 'a card for a scope made for one invitation is a card for that invitation too', json_encode($later));
    $owner->scopeCard('hall', null, null, null, true);
    $owner->pokeDoor('hall');
    $hall = [$onceOf($owner, 'hall'), in_array('hall', $owner->pokeList()['doors'], true)];
    $owner->pokeDoor('stue', false);
    $check($hall === [false, true] && $onceOf($owner, 'stue') === false && $owner->pokeList()['doors'] === ['hall'], 'the owner\'s word on a door for one invitation keeps it', json_encode($hall));

    $owner = $open($home('once-unmarked'), $clock);
    $owner->scopeNew('stue');
    mkdir($owner->home . DIRECTORY_SEPARATOR . 'scopes.json.tmp');
    $failed = $refusal(static fn () => $owner->scopeCard('stue', null, null, null, true));
    rmdir($owner->home . DIRECTORY_SEPARATOR . 'scopes.json.tmp');
    $check($failed !== null && str_contains($failed->getMessage(), 'aamio poke door stue --off takes that back') && $onceOf($owner, 'stue') === false && $owner->pokeList()['doors'] === ['stue'],
        'a card for one invitation that cannot be marked leaves a door and no mark', $failed?->getMessage() ?? '');

    // A service without read limits sends everything, so the budget is this runtime's to keep.
    $fake->ignoreBudget = true;
    $two = $inContact();
    [$sender, $receiver] = [$two->sender, $two->receiver];
    $junk = static fn () => $sender->client->send($two->answer['reply_to'], $sender->keys->seal($receiver->keys->public, Codec::json(['from' => $sender->keys->hashPrefix, 'text' => 'x', 'data' => ['aamio_pair' => 0]])), true, null);
    $junk();
    $first = $receiver->read()[0];
    $first['body']['data']['aamio_pair'] = 0;
    $budget = 2 * strlen(Codec::json($first)) + 10;
    for ($i = 0; $i < 3; $i++) {
        $junk();
    }
    $handed = $receiver->read(0, 50, $budget);
    $fake->ignoreBudget = false;
    $sizes = array_map(static fn (array $one): int => strlen(Codec::json($one)), $handed);
    $check($handed !== [] && (count($handed) === 1 || array_sum($sizes) <= $budget), 'a read hands over no more than its budget with steps of a pairing in it', json_encode([$budget, $sizes]));

    $knocker = $open($home('knocked-sender'), $clock);
    $answerer = $open($home('knocked-receiver'), $clock);
    $postId = $knocker->pokeSend($answerer->keys->hashPrefix)['post']['id'];
    $answerer->pokes()->readOnce(0);
    $fake->silent = true;
    $refusal(static fn () => $answerer->pokeAnswer($postId, 'Hei.'));
    $fake->silent = false;
    $notOpen = $refused(static fn () => $answerer->pokePair($postId));
    $before = $taken($knocker);
    $answerEntry = null;
    foreach ($answerer->outbox as $one) {
        if (is_array($one) && ($one['action_kind'] ?? null) === 'contact_reply') {
            $answerEntry = $one;
        }
    }
    $retried = $answerEntry === null ? null : array_column($answerer->outboxRetry($answerEntry['id']), 'status');
    $knocker->read();
    $asked = $answerer->pokePair($postId)['did'];
    $check($notOpen === 'pair_not_open' && $before === [] && $retried === ['delivered'] && $asked === 'asked' && $taken($knocker) === ['asked'],
        'the one who was knocked on pairs once its answer has been delivered', json_encode([$notOpen, $before, $retried, $asked]));

    $two = $inContact();
    [$a, $b, $postId] = [$two->sender, $two->receiver, $two->postId];
    $went = [$a->pokePair($postId)['did'], $taken($b), $b->pokePair($postId)['did'], $taken($a)];
    mkdir($a->home . DIRECTORY_SEPARATOR . 'outbox.json.tmp');
    $stopped = $refusal(static fn () => $a->pokePair($postId));
    rmdir($a->home . DIRECTORY_SEPARATOR . 'outbox.json.tmp');
    $digits = $kept($a, $postId)['code'];
    $quiet = $taken($b);
    $said = $a->pokePair($postId, $digits, 'kari')['did'];
    $check($went === ['asked', ['asked'], 'joined', ['answered']] && $stopped !== null && $quiet === [] && $said === 'said_yes' && $taken($b) === ['code', 'heard_yes'],
        'a number that has not left goes before the yes', json_encode([$went, $quiet, $said]));

    // The outbox entry is how the pairing knows its yes reached them: forgotten, it says so in the pairing first.
    $two = $toTheCode();
    [$a, $b, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $fake->lost = true;
    $failed = $refusal(static fn () => $a->pokePair($postId, $digits, 'kari'));
    $fake->lost = false;
    $retried = array_column($a->outboxRetry($failed->messageId), 'status');
    $unmarked = !array_key_exists('delivered', $kept($a, $postId)['out']);
    mkdir($a->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $unsaved = $refused(static fn () => $a->outboxForget($failed->messageId));
    $stillThere = array_key_exists($failed->messageId, $a->outbox);
    rmdir($a->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $forgot = $a->outboxForget($failed->messageId)['forgotten'];
    $marked = $kept($a, $postId)['out']['delivered'] ?? null;
    $heard = $taken($b);
    $b->pokePair($postId, $digits, 'ola');
    $check($failed instanceof \Aamio\SendFailed && $retried === ['delivered'] && $unmarked && $unsaved === 'not_saved' && $stillThere && $forgot === true && $marked === true
        && $heard === ['heard_yes', 'replay'] && $taken($a) === ['agreed'] && $names($a) === ['kari'], 'forgetting a yes that was delivered does not keep the partner back', json_encode([$retried, $unsaved, $heard]));

    // Forgotten, the next poke pair sent the same step again as a new message, which the other side had perhaps taken
    // already, and nothing could tell (a review of 12 December 2026).
    $yesOf = static fn (Runtime $runtime): array => array_values(array_map(static fn (array $one): string => $one['id'],
        array_filter($runtime->outbox, static fn (mixed $one): bool => is_array($one) && ($one['pair_step'] ?? null) === 'yes')));
    $pairNote = static fn (string $postId): string => 'This was the last step from this side in the pairing with the contact ' . $postId . ', and nothing of it was stored: aamio poke pair '
        . $postId . ' sends the step again as a new message, and the pairing goes on once it has reached them.';
    // The outbox and the contacts of a home that is not open, as another process leaves them.
    $rewrite = static function (string $home, string $name, callable $change): void {
        $path = $home . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, json_encode($change(json_decode((string) file_get_contents($path), true))));
    };
    foreach (['silent' => false, 'lost' => true] as $failure => $stored) {
        $two = $toTheCode();
        [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
        $a->pokePair($postId, $digits, 'kari');
        $heard = $taken($two->receiver);
        $fake->$failure = true;
        $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
        $fake->$failure = false;
        $b = $restarted($two, 'receiver');
        $open1 = $refused(static fn () => $b->outboxForget($failed->messageId));
        $stays = [array_key_exists($failed->messageId, $b->outbox), $kept($b, $postId)['out']];
        $b = $restarted($two, 'receiver');
        $again = $b->pokePair($postId);
        $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $open1 === 'pair_step_open' && $stays === [true, ['step' => 'yes', 'id' => $failed->messageId]]
            && $again['did'] === 'sent_again' && $again['contact']['pair']['state'] === 'done' && $yesOf($b) === [$failed->messageId]
            && $taken($a) === ($stored ? ['agreed', 'replay'] : ['agreed']) && $names($a) === ['kari'] && $names($b) === ['ola'],
            'a step whose outcome is open is not forgotten while its pairing needs it (' . $failure . ')', json_encode([$open1, $stays, $again['did']]));
    }

    // The yes reached them, the partner could not be written, and the process ended before the id was written back.
    $two = $toTheCode();
    [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
    $a->pokePair($postId, $digits, 'kari');
    $heard = $taken($two->receiver);
    $blocked = $two->receiver->home . DIRECTORY_SEPARATOR . 'partners.json.tmp';
    mkdir($blocked);
    $two->receiver->pokePair($postId, $digits, 'ola');
    $two->receiver->close();
    rmdir($blocked);
    $sentId = null;
    $rewrite($two->receiver->home, 'contacts.json', static function (array $file) use ($postId, &$sentId): array {
        foreach ($file['contacts'] as $i => $one) {
            if ($one['id'] === $postId) {
                $sentId = $one['pair']['out']['id'];
                $file['contacts'][$i]['pair']['out'] = ['step' => 'yes', 'id' => null];
            }
        }

        return $file;
    });
    $b = $two->receiver = $open($two->receiver->home, $two->clock);
    $said = $b->outboxForget((string) $sentId);
    $marked = $kept($b, $postId)['out'];
    $b = $restarted($two, 'receiver');
    $done = $b->pokePair($postId)['contact']['pair']['state'];
    $check($heard === ['heard_yes'] && is_string($sentId) && $said['forgotten'] === true && !array_key_exists('pair_note', $said) && $marked === ['step' => 'yes', 'id' => $sentId, 'delivered' => true]
        && $done === 'done' && $yesOf($b) === [] && $taken($a) === ['agreed'] && $names($a) === ['kari'] && $names($b) === ['ola'],
        'forgetting a step delivered before its id was written back keeps that it reached them', json_encode([$said, $marked, $done]));

    // The same through a door for one invitation, whose owner says the last yes: the door goes when the pairing is done.
    $two = $carded(null, 'stue-tv', true);
    [$a, $postId] = [$two->sender, $two->postId];
    $went = [$a->pokePair($postId)['did'], $taken($two->receiver), $two->receiver->pokePair($postId)['did'], $taken($a)];
    $digits = $a->pokePair($postId)['contact']['pair']['code'];
    $went[] = $taken($two->receiver);
    $a->pokePair($postId, $digits, 'kari');
    $went[] = $taken($two->receiver);
    $blocked = $two->receiver->home . DIRECTORY_SEPARATOR . 'partners.json.tmp';
    mkdir($blocked);
    $two->receiver->pokePair($postId, $digits, 'ola');
    $two->receiver->close();
    rmdir($blocked);
    $sentId = null;
    $rewrite($two->receiver->home, 'contacts.json', static function (array $file) use ($postId, &$sentId): array {
        foreach ($file['contacts'] as $i => $one) {
            if ($one['id'] === $postId) {
                $sentId = $one['pair']['out']['id'];
                $file['contacts'][$i]['pair']['out'] = ['step' => 'yes', 'id' => null];
            }
        }

        return $file;
    });
    $b = $two->receiver = $open($two->receiver->home, $two->clock);
    $forgot = $b->outboxForget((string) $sentId)['forgotten'];
    $b = $restarted($two, 'receiver');
    $done = $b->pokePair($postId)['contact']['pair']['state'];
    $check($went === ['asked', ['asked'], 'joined', ['answered'], ['code'], ['heard_yes']] && is_string($sentId) && $forgot === true && $done === 'done' && $yesOf($b) === []
        && $taken($a) === ['agreed'] && $b->scopeList() === [] && $b->pokeList()['doors'] === [] && $names($b) === ['ola'],
        'a door for one invitation goes when a forgotten yes had reached them', json_encode([$went, $done, $b->pokeList()['doors']]));

    $two = $toTheCode();
    [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
    $a->pokePair($postId, $digits, 'kari');
    $heard = $taken($two->receiver);
    $fake->refuse = true;
    $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
    $fake->refuse = false;
    $b = $restarted($two, 'receiver');
    $w = $b->contactList()[0]['w'];
    mkdir($b->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $unsaved = $refused(static fn () => $b->outboxForget($failed->messageId));
    rmdir($b->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $asItWas = [array_key_exists($failed->messageId, $b->outbox), $kept($b, $postId)['out']];
    $said = $b->outboxForget($failed->messageId);
    $marked = $kept($b, $postId)['out'];
    $b = $restarted($two, 'receiver');
    $calls = count($fake->calls);
    $shown = $b->pokePair($postId)['contact']['pair'];
    $writes = array_values(array_filter(array_slice($fake->calls, $calls), static fn (array $call): bool => $call[0] === 'POST' && str_ends_with($call[1], '/' . $w)));
    $over = array_filter($notes($b, 'pair_over'), static fn (array $one): bool => str_contains($one['what'], 'The send was ' . $failed->messageId . ', answered 403.'));
    $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $unsaved === 'not_saved' && $asItWas === [true, ['step' => 'yes', 'id' => $failed->messageId]]
        && $said['forgotten'] === true && !array_key_exists('pair_note', $said) && $marked === ['step' => 'yes', 'id' => $failed->messageId, 'refused' => 403]
        && [$shown['state'], $shown['why']] === ['over', 'unreachable'] && $writes === [] && $over !== [] && $taken($a) === [] && $a->partnerList() === [] && $b->partnerList() === [],
        'forgetting a step its inbox refused for good ends the pairing, and sends nothing new', json_encode([$unsaved, $marked, $shown, $writes]));

    foreach (['try_later', 'never_left'] as $how) {
        $two = $toTheCode();
        [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
        $a->pokePair($postId, $digits, 'kari');
        $heard = $taken($two->receiver);
        $fake->{$how === 'try_later' ? 'tryLater' : 'silent'} = true;
        $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
        $fake->tryLater = false;
        $fake->silent = false;
        $two->receiver->close();
        if ($how === 'never_left') {
            // As a stop before the post leaves it: a gate that asked for more work than this machine would do.
            $rewrite($two->receiver->home, 'outbox.json', static function (array $outbox) use ($failed): array {
                $outbox[$failed->messageId] = array_diff_key(array_merge($outbox[$failed->messageId], ['status' => 'stopped', 'last_status' => null]), ['ever_open' => true, 'posting' => true]);

                return $outbox;
            });
        }
        $b = $two->receiver = $open($two->receiver->home, $two->clock);
        $said = $b->outboxForget($failed->messageId);
        $marked = [$kept($b, $postId)['out'], $yesOf($b)];
        $again = $b->pokePair($postId);
        $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $said['outcome'] === ($how === 'try_later' ? 'refused' : 'never_sent') && ($said['pair_note'] ?? null) === $pairNote($postId)
            && $marked === [['step' => 'yes', 'id' => null], []] && $again['did'] === 'sent_again' && $again['contact']['pair']['state'] === 'done'
            && $taken($a) === ['agreed'] && $names($a) === ['kari'] && $names($b) === ['ola'],
            'forgetting a step of which nothing was stored says the next poke pair sends it again (' . $how . ')', json_encode([$said, $marked, $again['did']]));
    }

    // Only a yes is finished by a read: a number their inbox will not take is found by the next poke pair, which ends the
    // pairing and sends nothing.
    $two = $inContact();
    [$a, $b, $postId] = [$two->sender, $two->receiver, $two->postId];
    $went = [$a->pokePair($postId)['did'], $taken($b)];
    $fake->refuse = true;
    $refusedNumber = $refusal(static fn () => $b->pokePair($postId));
    $fake->refuse = false;
    $w = $b->contactList()[0]['w'];
    $calls = count($fake->calls);
    $shown = $b->pokePair($postId)['contact']['pair'];
    $writes = array_values(array_filter(array_slice($fake->calls, $calls), static fn (array $call): bool => $call[0] === 'POST' && str_ends_with($call[1], '/' . $w)));
    $check($went === ['asked', ['asked']] && $refusedNumber instanceof \Aamio\SendFailed && [$shown['state'], $shown['why']] === ['over', 'unreachable'] && $writes === [] && $taken($a) === [],
        'a step before the yes that their inbox refuses for good ends the pairing at the next poke pair', json_encode([$shown, $writes]));

    // What a runtime says to do with an outbox it cannot read: move it away, and start without what was in it. A step
    // that had reached them is known by the pairing as such, and is not sent again.
    $two = $inContact();
    [$b, $postId] = [$two->receiver, $two->postId];
    $went = [$two->sender->pokePair($postId)['did'], $taken($b), $kept($two->sender, $postId)['out']['delivered'] ?? null];
    $two->sender->close();
    rename($two->sender->home . DIRECTORY_SEPARATOR . 'outbox.json', $two->sender->home . DIRECTORY_SEPARATOR . 'outbox.json.moved');
    $a = $two->sender = $open($two->sender->home, $two->clock);
    $check($went === ['asked', ['asked'], true] && $a->outbox === [] && $a->pokePair($postId)['did'] === 'nothing' && $taken($b) === [],
        'a step that reached them is known to have when the outbox is moved away', json_encode($went));

    // The first send of the yes never left, and the second one's answer was lost: the step's state is the second one's.
    // Looked for by what it is, the first was found, and every poke pair sent the yes again as a new message.
    $two = $toTheCode();
    [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
    $a->pokePair($postId, $digits, 'kari');
    $heard = $taken($two->receiver);
    $fake->silent = true;
    $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
    $fake->silent = false;
    $two->receiver->close();
    // As a stop before the post leaves it: a gate that asked for more work than this machine would do.
    $rewrite($two->receiver->home, 'outbox.json', static function (array $outbox) use ($failed): array {
        $outbox[$failed->messageId] = array_diff_key(array_merge($outbox[$failed->messageId], ['status' => 'stopped', 'last_status' => null]), ['ever_open' => true, 'posting' => true]);

        return $outbox;
    });
    $b = $two->receiver = $open($two->receiver->home, $two->clock);
    $fake->lost = true;
    $second = $refusal(static fn () => $b->pokePair($postId));
    $fake->lost = false;
    $both = [$yesOf($b), $kept($b, $postId)['out']];
    $again = $b->pokePair($postId);
    $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $second instanceof \Aamio\SendFailed
        && $both === [[$failed->messageId, $second->messageId], ['step' => 'yes', 'id' => $second->messageId]] && $again['did'] === 'sent_again' && $again['contact']['pair']['state'] === 'done'
        && $yesOf($b) === [$failed->messageId, $second->messageId] && $taken($a) === ['agreed', 'replay'] && $names($a) === ['kari'] && $names($b) === ['ola'],
        'the send a step was given last is the one looked at, when an earlier one never left', json_encode([$both, $again['did']]));

    // Two stops around the yes: the first send never left, and the second reached them and the process ended before its
    // id was written into the pairing. The pairing still named the first, and the next poke pair sent the yes a third time
    // as a new message, which the other side took as the same yes again (a review of 12 December 2026).
    $two = $toTheCode();
    [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
    $a->pokePair($postId, $digits, 'kari');
    $heard = $taken($two->receiver);
    $fake->silent = true;
    $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
    $fake->silent = false;
    $two->receiver->close();
    $rewrite($two->receiver->home, 'outbox.json', static function (array $outbox) use ($failed): array {
        $outbox[$failed->messageId] = array_diff_key(array_merge($outbox[$failed->messageId], ['status' => 'stopped', 'last_status' => null]), ['ever_open' => true, 'posting' => true]);

        return $outbox;
    });
    // A stop right after the outbox took the outcome of the second send: the home is as it was before that send, its
    // outbox aside.
    $receiverHome = $two->receiver->home;
    $files = static function () use ($receiverHome): array {
        $found = [];
        foreach (scandir($receiverHome) ?: [] as $file) {
            if ($file !== 'outbox.json' && is_file($receiverHome . DIRECTORY_SEPARATOR . $file)) {
                $found[$file] = (string) file_get_contents($receiverHome . DIRECTORY_SEPARATOR . $file);
            }
        }

        return $found;
    };
    $before = $files();
    $b = $two->receiver = $open($receiverHome, $two->clock);
    $b->pokePair($postId);
    $b->close();
    foreach (array_keys(array_diff_key($files(), $before)) as $file) {
        unlink($receiverHome . DIRECTORY_SEPARATOR . $file);
    }
    foreach ($before as $file => $bytes) {
        file_put_contents($receiverHome . DIRECTORY_SEPARATOR . $file, $bytes);
    }
    $b = $two->receiver = $open($receiverHome, $two->clock);
    $went = [$yesOf($b), $kept($b, $postId)['out'] ?? null];
    $reached = Runtime::outboxOutcome($b->outbox[$went[0][1] ?? ''] ?? null);
    $again = $b->pokePair($postId);
    $came = $taken($a);
    $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && count($went[0]) === 2 && $went[0][0] === $failed->messageId
        && $went[1] === ['step' => 'yes', 'id' => $failed->messageId] && $reached === 'delivered' && $yesOf($b) === $went[0]
        && ($kept($b, $postId)['out']['id'] ?? null) === $went[0][1] && ($again['contact']['pair']['state'] ?? null) === 'done'
        && $came === ['agreed'] && $names($a) === ['kari'] && $names($b) === ['ola'],
        'a yes that reached them after one that never left is found when its id was not written back', json_encode([$went, $reached, $again['did'] ?? null, $came]));

    // The first try of the yes left by a stop before its post, and the second stored at the service with its answer lost and
    // a stop before its id was written: the first in the outbox as sending and never tried, in the same second as the second
    // or one before it, and the pairing still naming the first. Opened again, the first was read as open beside the second,
    // and in the same second the pairing went on with the first: the yes went a third time as a new message (a review of 13
    // December 2026).
    foreach ([0, 1] as $apart) {
        $two = $toTheCode();
        [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
        $a->pokePair($postId, $digits, 'kari');
        $heard = $taken($two->receiver);
        $fake->silent = true;
        $first = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
        $fake->silent = false;
        $two->receiver->close();
        $rewrite($two->receiver->home, 'outbox.json', static function (array $outbox) use ($first): array {
            $outbox[$first->messageId] = array_diff_key(array_merge($outbox[$first->messageId], ['status' => 'stopped', 'last_status' => null]), ['ever_open' => true, 'posting' => true]);

            return $outbox;
        });
        $b = $two->receiver = $open($two->receiver->home, $two->clock);
        $fake->lost = true;
        $second = $refusal(static fn () => $b->pokePair($postId));
        $fake->lost = false;
        $b->close();
        $rewrite($b->home, 'outbox.json', static function (array $outbox) use ($first, $second, $apart): array {
            $outbox[$first->messageId] = array_diff_key(array_merge($outbox[$first->messageId], ['status' => 'sending', 'attempts' => 0, 'last_status' => null,
                'created_at' => $outbox[$second->messageId]['created_at'] - $apart]), ['ever_open' => true, 'posting' => true]);

            return $outbox;
        });
        $rewrite($b->home, 'contacts.json', static function (array $file) use ($first): array {
            $file['contacts'][0]['pair']['out'] = ['step' => 'yes', 'id' => $first->messageId];

            return $file;
        });
        $b = $two->receiver = $open($b->home, $two->clock);
        $forgot = $refusal(static fn () => $b->outboxForget($second->messageId));
        $again = $b->pokePair($postId);
        $came = $taken($a);
        $check($heard === ['heard_yes'] && $first instanceof \Aamio\SendFailed && $second instanceof \Aamio\SendFailed
            && $forgot instanceof Coded && $forgot->errorCode() === 'pair_step_open' && $yesOf($b) === [$first->messageId, $second->messageId]
            && ($kept($b, $postId)['out']['id'] ?? null) === $second->messageId && ($again['contact']['pair']['state'] ?? null) === 'done'
            && $came === ['agreed', 'replay'] && $names($a) === ['kari'] && $names($b) === ['ola'],
            'a yes whose second try was stored with its answer lost goes on as that try (' . $apart . ' s apart)',
            json_encode([$forgot instanceof Coded ? $forgot->errorCode() : null, $yesOf($b), $kept($b, $postId)['out'] ?? null, $came]));
    }

    // The yes stored at the service with its answer lost. With contacts.json unreadable for the process that forgot it, the
    // step looked like no pairing's and went, and the next poke pair sent the yes again as a new message (a review of 13
    // December 2026). A file that holds no list of contacts, or lists something that is no record, says nothing sure of them
    // either: {"contacts": {}} is no list, though an array decoded from it looks like one.
    // A row that is no contact as one is written, or an empty file, which this home never writes, says nothing sure either,
    // and the file is not cleaned while it does, so the next process refuses as well (the second review that day).
    foreach (['not JSON' => '{not json', 'no list' => '{"version":1,"contacts":{}}', 'no record' => '{"version":1,"contacts":[null]}',
        'no contact' => '{"version":1,"contacts":[{}]}', 'empty' => ''] as $about => $damaged) {
    $two = $toTheCode();
    [$a, $postId, $digits] = [$two->sender, $two->postId, $two->code];
    $a->pokePair($postId, $digits, 'kari');
    $heard = $taken($two->receiver);
    $fake->lost = true;
    $failed = $refusal(static fn () => $two->receiver->pokePair($postId, $digits, 'ola'));
    $fake->lost = false;
    $contactsPath = $two->receiver->home . DIRECTORY_SEPARATOR . 'contacts.json';
    $whole = (string) file_get_contents($contactsPath);
    $two->receiver->close();
    file_put_contents($contactsPath, $damaged);
    $unread = [];
    $stillThere = true;
    $asItWas = true;
    foreach ([1, 2] as $process) {
        $b = $two->receiver = $open($two->receiver->home, $two->clock);
        foreach ([1, 2] as $attempt) {
            $error = $refusal(static fn () => $b->outboxForget($failed->messageId));
            $unread[] = $error instanceof Coded ? $error->errorCode() : ($error === null ? null : get_class($error));
            if ($process === 1 && $attempt === 1) {
                $different = $b->pokeSend($a->keys->hashPrefix, text: 'An independent invitation');
                $asItWas = $asItWas && $different['contact'] === null && isset($different['contact_note'])
                    && file_get_contents($contactsPath) === $damaged;
            }
        }
        $stillThere = $stillThere && array_key_exists($failed->messageId, $b->outbox);
        $b->close();
        $asItWas = $asItWas && file_get_contents($contactsPath) === $damaged;
    }
    file_put_contents($contactsPath, $whole);
    $b = $two->receiver = $open($two->receiver->home, $two->clock);
    $again = $b->pokePair($postId);
    $came = $taken($a);
    $check($heard === ['heard_yes'] && $failed instanceof \Aamio\SendFailed && $unread === array_fill(0, 4, 'state_unreadable') && $stillThere && $asItWas
        && ($again['contact']['pair']['state'] ?? null) === 'done' && $yesOf($b) === [$failed->messageId] && $came === ['agreed', 'replay']
        && $names($a) === ['kari'] && $names($b) === ['ola'],
        'a step is not forgotten while contacts.json cannot be read, in this process or the next, and the file stays as it was (' . $about . ')',
        json_encode([$unread, $stillThere, $asItWas, $again['did'] ?? null, $came]));
    }

    $two = $inContact();
    [$sender, $receiver, $postId] = [$two->sender, $two->receiver, $two->postId];
    $sender->pokePair($postId);
    $taken($receiver);
    $sender->close();
    $rewrite($sender->home, 'contacts.json', static function (array $file): array {
        $file['contacts'][0]['pair']['out'] = ['step' => 'commit', 'id' => null];

        return $file;
    });
    $other = null;
    $rewrite($sender->home, 'outbox.json', static function (array $outbox) use ($postId, &$other): array {
        foreach ($outbox as $id => $one) {
            if (($one['pair_id'] ?? null) === $postId) {
                $outbox[$id]['to_key'] = Keys::generate()->public;
                $other = $id;
            }
        }

        return $outbox;
    });
    $two->sender = $sender = $open($sender->home, $two->clock);
    $sender->pokePair($postId);
    $sends = count(array_filter($sender->outbox, static fn (mixed $one): bool => is_array($one) && ($one['pair_id'] ?? null) === $postId));
    $out = $kept($sender, $postId)['out'];
    $check($sends === 2 && is_string($other) && $out['id'] !== null && $out['id'] !== $other, 'an entry of the same step to another key is not taken for the one this side sent', json_encode([$sends, $out]));

    $two = $toTheCode();
    [$a, $postId] = [$two->sender, $two->postId];
    $before = $kept($a, $postId);
    $commit = array_values(array_filter($a->outbox, static fn (mixed $one): bool => is_array($one) && ($one['pair_id'] ?? null) === $postId && ($one['pair_step'] ?? null) === 'commit'))[0]['id'] ?? null;
    $forgot = $a->outboxForget((string) $commit)['forgotten'];
    $check($before['out']['step'] === 'reveal' && $forgot === true && $kept($a, $postId) === $before, 'forgetting an earlier step leaves the pairing as it is', json_encode([$before['out'], $kept($a, $postId)['out']]));

    $two = $toTheCode();
    [$a, $b, $postId, $digits] = [$two->sender, $two->receiver, $two->postId, $two->code];
    $fake->silent = true;
    $failed = $refusal(static fn () => $a->pokePair($postId, $digits, 'kari'));
    $fake->silent = false;
    $b->pokePair($postId, null, null, true);
    $ended = [$taken($a), $kept($a, $postId)['state']];
    $said = $a->outboxForget($failed->messageId);
    $check($failed instanceof \Aamio\SendFailed && $ended === [['refused'], 'over'] && $said['forgotten'] === true && $said['outcome'] === 'unknown' && !array_key_exists('pair_note', $said),
        'a step of a pairing that is over is forgotten as any message', json_encode([$ended, $said]));

    // A transport may be called 0, which is a name and no false.
    $check(str_contains(Pair::said('p1', $view('done', 'you', ['you' => 'yes', 'they' => 'yes', 'name' => 'ola', 'bound' => '0'])), ', bound to 0: messages to them go over it'),
        'a medium bound to a transport called 0 is said to be bound');

    // A door is the owner's to make, on the command line, and the card tool says of itself that it changes nothing: one
    // that marked a scope to be taken out of the home, with its key, would say something untrue.
    $owner = $open($home('mcp-card'), $clock);
    $owner->scopeNew('stue');
    $server = new McpServer($owner);
    $tool = $plain(array_column(McpServer::coreTools(), null, 'name')['aamio_scope_card'] ?? []);
    $unfit = [];
    foreach ([true, false, 'yes'] as $given) {
        $said = $plain($server->handle($request(['name' => 'aamio_scope_card', 'arguments' => ['scope' => 'stue', 'once' => $given]], $form))['result'] ?? []);
        $unfit[] = [$said['isError'] ?? null, $said['structuredContent']['error_code'] ?? null];
    }
    $made = $plain($server->handle($request(['name' => 'aamio_scope_card', 'arguments' => ['scope' => 'stue']], $form))['result'] ?? []);
    // Nor by a caller that came past the schema.
    $direct = $plain($server->dispatch('aamio_scope_card', ['scope' => 'stue', 'once' => true])['structuredContent'] ?? ['once' => 1]);
    $check(array_keys($tool['inputSchema']['properties']) === ['scope', 'name', 'valid_for', 'via'] && ($tool['annotations']['readOnlyHint'] ?? null) === true
        && $unfit === [[true, 'invalid_arguments'], [true, 'invalid_arguments'], [true, 'invalid_arguments']] && ($made['isError'] ?? null) === false
        && !array_key_exists('once', $made['structuredContent'] ?? ['once' => 1]) && !array_key_exists('once', $direct) && array_key_exists('card', $direct) && $owner->pokeList()['doors'] === []
        && !str_contains((string) file_get_contents($owner->home . DIRECTORY_SEPARATOR . 'scopes.json'), 'once'),
        'over MCP no door is made for one invitation: the card tool takes no once', json_encode([$unfit, $made['isError'] ?? null]));
})();

// The command line, as a child of its own: what can be seen to be wrong from the command line alone is refused before a
// home is made, and the commands that ask the network nothing answer from the home.
if (isset($cliRun, $childPhp) && trim((string) ($able ?? '')) === 'yes') {
    (static function () use ($check, $cliRun, $childPhp, $root): void {
        $dir = $root . DIRECTORY_SEPARATOR . 'pairing-cli';
        mkdir($dir, 0700, true);
        $aamio = static fn (string $home, string ...$words): array => $cliRun(array_merge($childPhp, [dirname(__DIR__) . '/bin/aamio', '--home', $home, '--host', 'http://127.0.0.1:9'], $words));
        $unmade = $dir . DIRECTORY_SEPARATOR . 'never-made';
        $wrong = [];
        foreach ([[['poke', 'pair'], 'poke pair takes ID'], [['poke', 'pair', 'p1', '--code'], '--code needs a value.'], [['poke', 'pair', 'p1', '--name'], '--name needs a value.'],
            [['poke', 'pair', 'p1', '--no=now'], '--no takes no value.'], [['poke', 'pair', 'p1', 'p2'], 'poke pair takes ID'], [['poke', 'pair', 'p1', '--yes'], 'poke pair does not take --yes'],
            [['scope', 'card', 'stue', '--once=1'], '--once takes no value.']] as [$words, $said]) {
            [$status, $out, $err] = $aamio($unmade, ...$words);
            if ($status !== 2 || $out !== '' || !str_contains($err, $said)) {
                $wrong[] = implode(' ', $words) . ': ' . json_encode([$status, $out, $err]);
            }
        }
        $check($wrong === [] && !file_exists($unmade), 'a pairing command that is wrong for the command line says so on stderr with 2, and makes no home', implode('; ', $wrong));
        [$status, $out] = $aamio($unmade, 'poke', 'pair', '--help');
        [$status2, $out2] = $aamio($unmade, 'scope', 'card', '--help');
        $check($status === 0 && str_contains($out, 'poke pair ID [--code DIGITS --name NAME] [--no]') && $status2 === 0 && str_contains($out2, '[--once]') && !file_exists($unmade),
            'and says how it is used when asked, before any home is made', json_encode([$status, $out, $out2]));

        $home = $dir . DIRECTORY_SEPARATOR . 'home';
        [$status, $out] = $aamio($home, 'poke', 'pair', 'p-not-here');
        $check($status === 1 && (json_decode($out, true)['error_code'] ?? null) === 'contact_not_found', 'a pairing with a contact that is not here is refused, with nothing asked of the network', json_encode([$status, $out]));
        $wrong = [];
        foreach ([[['poke', 'pair', 'p1', '--no', '--code', '123456'], 'invalid_pair'], [['poke', 'pair', 'p1', '--code', '12345'], 'invalid_pair'], [['poke', 'pair', 'p1', '--name', 'kari'], 'invalid_pair'],
            [['poke', 'pair', 'p1', '--code', '123456', '--name', 'kari'], 'contact_not_found'], [['poke', 'pair', 'p1', '--no'], 'contact_not_found']] as [$words, $want]) {
            [$status, $out] = $aamio($home, ...$words);
            if ($status !== 1 || (json_decode($out, true)['error_code'] ?? null) !== $want) {
                $wrong[] = implode(' ', $words) . ': ' . json_encode([$status, $out]);
            }
        }
        $check($wrong === [], 'the digits, the name and the no reach the runtime as they were given', implode('; ', $wrong));
        [$status] = $aamio($home, 'scope', 'new', 'stue');
        [$status2, $out] = $aamio($home, 'scope', 'card', 'stue', '--once');
        $card = json_decode($out, true);
        $pokes = json_decode((string) file_get_contents($home . DIRECTORY_SEPARATOR . 'pokes.json'), true);
        $check($status === 0 && $status2 === 0 && ($card['once'] ?? null) === true && ($card['door_until'] ?? null) === ($card['expires_at'] ?? 0) + 3600 && ($pokes['doors'] ?? null) === ['stue'],
            'scope card --once makes the scope a door for one invitation, from the command line', json_encode([$status2, $out]));
        $aamio($home, 'scope', 'new', 'hall');
        [$status3, $out3] = $aamio($home, 'scope', 'card', '--once', 'hall');
        [$status4, $out4] = $aamio($home, 'poke', 'pair', '--no', 'p1');
        $check($status3 === 0 && (json_decode($out3, true)['once'] ?? null) === true && $status4 === 1 && (json_decode($out4, true)['error_code'] ?? null) === 'contact_not_found',
            '--once and --no are switches wherever they stand, as in the other runtimes', json_encode([$status3, $out3, $status4, $out4]));
    })();
}
