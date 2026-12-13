<?php

declare(strict_types=1);

/*
 * Pokes against poke_vectors.json, the file aamio-python's tests/test_poke_vectors.py and the Node runtime are tested
 * against as well.
 *
 * What counts as a poke for a key and what is kept of it, the contact object it is told as, the key and the
 * fingerprint of the one first answer, and the signature a cursor belongs to: the same from the same input in all
 * three runtimes, since a home is read by whichever of them runs in it. The file is made from the reference in
 * aamio-python and copied here as it is; a change to any of this is a change to the file, and this edition follows it.
 *
 * The key of an answer, its fingerprint and the signature are SHA-256 over a text, and the file holds that text beside
 * each. Here the text is made again and compared before it is hashed, so a difference in how JSON is written shows as
 * the character that differs. The file is read with its objects as objects: as arrays, {} and [] are one value.
 *
 * How a stream of events is read is in the file too, and is not tested here: nothing runs in the background in PHP,
 * so this runtime holds no stream of the board and reads the board when it is asked.
 *
 * Included by tests/run.php, with $check in scope.
 */

use Aamio\Contact;
use Aamio\Keys;
use Aamio\Pokes;

echo "pokes: the shared vectors\n";

(static function () use ($check): void {
    // As it is in the repository: a checkout on Windows may give each line a carriage return, which is not the file's.
    $asWritten = static fn (string $text): string => str_replace("\r\n", "\n", $text);
    $raw = $asWritten((string) file_get_contents(__DIR__ . '/poke_vectors.json'));
    $vectors = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    $python = dirname(__DIR__, 2) . '/aamio-python/tests/poke_vectors.json';
    $check(!is_file($python) || $asWritten((string) file_get_contents($python)) === $raw, 'the vectors are the file in aamio-python, byte for byte');
    $check(preg_match('/\A[\x0a\x20-\x7e]+\z/', $raw) === 1, 'the file is plain ASCII with no control byte but its line ends');
    $own = $vectors->own;
    $check($vectors->contact_version === Contact::VERSION && $vectors->kept === Pokes::KEPT && $vectors->max_places === Pokes::MAX_PLACES
        && $vectors->default_title === Contact::DEFAULT_TITLE && $vectors->default_text === Contact::DEFAULT_TEXT, 'and says what this version keeps, and the words of a poke without words');
    $check(hash('sha256', \Aamio\Codec::unb64url($own->key)) === $own->hash && $own->tag === Pokes::tag(substr($own->hash, 0, 8)) && Keys::hashPrefixOf($own->key) === substr($own->hash, 0, 8), 'the key of the vectors has the hash and the tag they say');

    $json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $copy = static fn (mixed $value): mixed => unserialize(serialize($value));
    // One line for a section: every case of it, and the ones that differ by what they are about.
    $section = static function (string $label, array $cases, callable $wrong) use ($check): void {
        $differ = [];
        foreach ($cases as $case) {
            try {
                $why = $wrong($case);
            } catch (\Throwable $error) {
                $why = get_class($error) . ': ' . $error->getMessage();
            }
            if ($why !== null) {
                $differ[] = $case->about . ' (' . $why . ')';
            }
        }
        $check($differ === [], $label . ', ' . count($cases) . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));
    };

    $section('a reply address is one that looks like an inbox address, and nothing else', $vectors->reply_address,
        static fn ($v) => Contact::replyAddress($v->value) === $v->address ? null : 'another address');
    $section('a post is believed only where its own body says it was posted', $vectors->listed_at,
        static fn ($v) => Contact::listedAt($v->at, $v->where, $v->post) === $v->listed ? null : $json(Contact::listedAt($v->at, $v->where, $v->post)));
    $section("where a poke came from is told by the place's address, in the order the places were given", $vectors->origins,
        static fn ($v) => $json(Contact::originsOf($v->at, $v->where, $v->tags, $v->own_tag)) === $json($v->origins) ? null : $json(Contact::originsOf($v->at, $v->where, $v->tags, $v->own_tag)));
    $section('the contact object of each kept poke is the one the vectors give, with its fields in their order', $vectors->contact, static function ($v) use ($json, $copy) {
        $record = $copy($v->record);
        $made = Contact::view($record, $v->own_prefix, $v->partner, $v->full);
        if ($json($made) !== $json($v->contact)) {
            return $json($made);
        }

        return $json($record) === $json($v->record) ? null : 'the view changed what is kept';
    });
    $section('the key of the one first answer is SHA-256 over the same text as in aamio-python', $vectors->action_key, static function ($v) {
        $text = Contact::canonical(['aamio-contact-reply-v1', $v->owner_hash, $v->board, $v->post_id]);
        if ($text !== $v->canonical) {
            return $text;
        }

        return 'cr-' . hash('sha256', $v->canonical) === $v->key && Contact::actionKey($v->owner_hash, $v->board, $v->post_id) === $v->key ? null : 'another key';
    });
    $section("the digest of an answer's words is over their exact UTF-8 bytes", $vectors->text_digest,
        static fn ($v) => bin2hex($v->text) === $v->utf8_hex && Contact::textDigest($v->text) === $v->sha256 ? null : bin2hex($v->text));
    $section('the fingerprint of an answer is SHA-256 over the same text as in aamio-python', $vectors->fingerprint, static function ($v) use ($json) {
        $fields = json_decode($v->canonical, false, 512, JSON_THROW_ON_ERROR);
        if (array_keys(get_object_vars($fields)) !== ['post_id', 'reply_w', 'scope_addresses', 'sender_key', 'text']) {
            return 'other fields: ' . $json(array_keys(get_object_vars($fields)));
        }
        if (Contact::canonical($fields) !== $v->canonical) {
            return Contact::canonical($fields);
        }

        return hash('sha256', $v->canonical) === $v->fingerprint && Contact::fingerprint($v->record, $v->text) === $v->fingerprint ? null : 'another fingerprint';
    });
    $section('the signature a cursor belongs to is the one aamio-python makes for the same places', $vectors->signature,
        static fn ($v) => substr(hash('sha256', $v->canonical), 0, 16) === $v->signature && Pokes::placesSignature($v->where) === $v->signature ? null : Pokes::placesSignature($v->where));
    $section('what counts as a poke, and what is kept of it, is what the vectors say', $vectors->consider, static function ($v) use ($json, $copy) {
        $kept = $copy($v->kept);
        $post = $copy($v->post);
        $fresh = Pokes::consider($kept, $post, $v->at, $v->where, $v->now, $v->own->key, $v->own->hash);
        if ($fresh !== $v->new) {
            return $fresh ? 'taken as new' : 'not taken as new';
        }
        if ($json($kept) !== $json($v->pokes)) {
            return $json($kept);
        }

        return $json($post) === $json($v->post) ? null : 'the post was changed';
    });
    $section('a kept poke has the time left the vectors give, on the steady clock for one heard on the local network on a machine whose clock is not trusted', $vectors->left,
        static fn ($v) => Pokes::pokeLeft($v->record, $v->wall, $v->steady, $v->boot) === $v->left ? null : 'gave ' . var_export(Pokes::pokeLeft($v->record, $v->wall, $v->steady, $v->boot), true));
    $section('a poke is told as the vectors say: from a key not met, where it came from and no words', $vectors->view, static function ($v) use ($json, $copy) {
        $record = $copy($v->record);
        $partner = null;
        foreach ($v->partners as $one) {
            if ($one->key === ($record->key ?? null)) {
                $partner = $one->name;
                break;
            }
        }
        $made = Pokes::view($record, substr($v->own->hash, 0, 8), $partner, $v->full);
        if ($json($made) !== $json($v->shown)) {
            return $json($made);
        }

        return $json($record) === $json($v->record) ? null : 'the view changed what is kept';
    });

    // Half of a character has no UTF-8 bytes of its own: no digest, no key and no fingerprint is made of it.
    $half = "a\xed\xa0\x80";
    $refused = 0;
    foreach ([fn () => Contact::textDigest($half), fn () => Contact::fingerprint((object) ['id' => 'p', 'key' => 'k', 'w' => null], $half), fn () => Contact::actionKey('hash', 'board', "\xf0\x9f")] as $made) {
        try {
            $made();
        } catch (\InvalidArgumentException) {
            $refused++;
        }
    }
    $check($refused === 3, 'text with half a character has no digest, as it is not UTF-8');

    // A post whose id is a number, or a name PHP gives a meaning, is kept as any other, by its id as text.
    $case = $vectors->consider[0];
    foreach (['0', '123', '-1', '1.5', 'true', 'null', '__proto__', 'id', "9007199254740993"] as $id) {
        $kept = new \stdClass();
        $post = $copy($case->post);
        $post->id = $id;
        $first = Pokes::consider($kept, $post, [0], $case->where, $case->now, $case->own->key, $case->own->hash);
        $again = Pokes::consider($kept, $copy($post), [0], $case->where, $case->now, $case->own->key, $case->own->hash);
        $names = array_map('strval', array_keys(get_object_vars($kept)));
        $written = json_decode($json(Pokes::stateOf((object) ['pokes' => $kept])), false, 512, JSON_THROW_ON_ERROR);
        $check($first === true && $again === false && $names === [$id] && $kept->{$id}->id === $id && $written->pokes instanceof \stdClass && ($written->pokes->{$id}->id ?? null) === $id,
            'a post with the id ' . $id . ' is kept under that id, as a member of an object and not an index of a list');
    }
    $kept = new \stdClass();
    $post = $copy($case->post);
    $post->id = "\0hidden";
    $check(Pokes::consider($kept, $post, [0], $case->where, $case->now, $case->own->key, $case->own->hash) === false && get_object_vars($kept) === [],
        'a post whose id starts with a zero byte, which no member of an object here can be called, is no poke');

    // pokes.json as it is read: a value of the wrong shape is read as not there, and the eight fields come in their order.
    $empty = Pokes::stateOf(null);
    $check($json($empty) === '{"listen":true,"clock":"trusted","doors":[],"places":"","cursor":0,"read_again":false,"pokes":{},"told":[]}', 'a home with no pokes.json has the eight fields, with nothing kept');
    $odd = json_decode('{"listen":0,"clock":"Untrusted","doors":{"a":1},"places":7,"cursor":-1,"read_again":"yes","pokes":[{"expire_at":1,"key":"k"}],"told":"x"}', false);
    $check($json(Pokes::stateOf($odd)) === $json($empty), 'and a file whose values are of the wrong shape is read as that home');
    $held = json_decode('{"listen":false,"clock":"untrusted","doors":["knock",5,"side"],"places":"abc","cursor":41,"read_again":true,"pokes":{"p1":{"id":"p1","key":"k","expire_at":99},"p2":{"key":"k","expire_at":"soon"},"p3":[1],"7":{"key":"k","expire_at":5}},"told":["p1",null,"7"]}', false);
    $check($json(Pokes::stateOf($held)) === '{"listen":false,"clock":"untrusted","doors":["knock","side"],"places":"abc","cursor":41,"read_again":true,"pokes":{"p1":{"id":"p1","key":"k","expire_at":99},"7":{"key":"k","expire_at":5}},"told":["p1","7"]}',
        'what is kept is kept as it is, and what is no poke, no door and no id is left out');
})();
