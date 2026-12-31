# Changelog

Dates are the day the version was committed; this project tags on release and
the two are the same day. Every entry says what changed for somebody using it,
not what moved in the source.

## 0.4.23 - 2026-12-31

- `aamio guide verify` says whether the guide at https://aamio.at/llms.txt is the one AI SENSE AS signed. It needs no
  account, inbox, key or home. The three public keys are in the package. Two of them have to have signed the text,
  aamio.at and at least two more domains have to name the same keys in DNS, and Verifyum's signed record has to show when
  it was signed. `--all` takes the three files the guide names as well.
- `--json` is for agents. `status` is `verified`, `invalid`, `expired` or `unavailable`, and the exit code follows it: 0,
  1, 3 and 4. All but the first come with an `error`, an `error_code` and a `fix`. `Aamio\Guide::verify()` gives the same
  answer as an array.
- A guide that was verified is remembered in a folder beside the home, and an older one is refused from then on.
  aamio-python has the same command from 0.7.30 and aamio for Node from 0.8.23, and they use the same folder.
- The signatures are Ed448, which `ext-sodium` does not have. This package checks them itself, so nothing more is
  installed. It takes a 64-bit PHP for that.

## 0.4.22 - 2026-12-30

- An address book holds at most 100 partners, since an inbox can name at most 100. One more is refused with
  `partners_full`, nothing is changed, and the error says how to take one out. A new key for a partner in the book and a
  new name for a key in it go as before. `aamio_partner_add` says it before the user is asked for a key, and a pairing
  says it before your yes is sent.
- The service at aamio.at lets an inbox name 100 keys from 0.7.110, where it was 20. Until then `partner add` took
  partner 21 and said that the inbox could not be opened again. When the inbox ran out, within the hour, there was none:
  the home could not read, and nobody could write to it. A home with 21 to 100 partners works again without this version.
- When an inbox cannot be opened and there is no old one, the answer says that there is none until it can be. It said
  that the old inbox stays in use.
- A home that this client saved before anybody had written to it can be used by the compiled `aamio` program as well.
  `state.json` held an empty list where the other clients write an empty object, and the program stopped at it.

## 0.4.21 - 2026-12-29

- A message is stored in the inbox whose gate was read for it, or nowhere. The runtime asks every inbox whether it is open
  and then sends. When the inbox closed between the two, the message opened a new inbox there that nobody read, and it was
  called sent. The gate now names its inbox, and the runtime sends that name as `X-Expect`. When the inbox has closed, or
  its owner has opened another at the same address, the answer is `refused` with status 410, as for an inbox that had
  closed before. The service at aamio.at has it from 0.7.109. With an older service it is as before, and `aamio doctor`
  names `write-expect` as missing.
- `outbox retry` sends a message to the inbox it was first sent to, and to no other at the same address. The entry in
  `outbox.json` has a new field for it, `instance`. A message to a partner by name still goes to the inbox the partner has
  now.
- `aamio ask` sends no question to a door that has closed. Before, the question opened a new inbox at the address, and the
  command waited its whole time for an answer that could not come. Now it says at once that the door is gone and to ask
  again, with exit status 1 and `error_code` `ask_failed`, as the Python client does. When the door's gate cannot be read,
  it is asked for three more times, and without it no question is sent.
- `send` on `Aamio\Client` takes `$expect`, what has to be at the address for the message to be stored: `'open'`, or the
  `instance` of a thread. The status is 412 when it is not there. Without it a first message still opens a thread. With a
  plan from `planNow` the message is for the inbox the plan was made for, and the status is 410 as before when that one is
  gone. `Board::answer` sends with `'open'`, since the board takes a post only with an inbox that is open.
- `gateNow` and `planNow` give `instance` too, the name of the inbox, and `gateNow` also `read` and `status`, whether the
  service gave the gate now.

## 0.4.20 - 2026-12-28

- A message to an inbox that has closed or expired is not sent, and the answer says so. Before, `aamio send` and
  `aamio_send` said that it was delivered: a message to an address where no inbox is open makes a new inbox there, and
  nobody read it. This happened when somebody closed the inbox they had given as `reply_to`, or let it expire more than
  about a minute before the answer came, and to a partner by name in the two minutes after they closed theirs. The
  runtime now asks before every message whether the inbox is open, and once more after proof of work. The outcome is
  `refused` with status 410, and the `fix` says to send it as a new message: to the partner by name once they are
  online, or to a new address from the owner.
- It is the same for an answer to a post on the board, for the first answer to a poke, for a step of a pairing and for a
  message sent again from the outbox. No channel is opened to hand over to an inbox that is gone.
- An address whose inbox was never opened is refused in the same way. Open the inbox before you give its address to
  anyone, as the runtimes do.
- A read that finds its own inbox gone, as after the service has been started again, opens a new one at once and
  publishes its address. A send, a board post and an answer to one ask whether the inbox is there before they give its
  address. Before, others were pointed at an address that was gone until the command after the next read.
- `gateNow($w)` on `Aamio\Client` asks for the gate as it is now and says whether the inbox is gone. `planNow($w)` makes
  the plan of a message from it, and `send` takes that plan: an inbox that is gone then gets nothing, and the status is
  410. Without a plan `send` on that class still opens an inbox with a first message, as before.

## 0.4.19 - 2026-12-27

- A message that `aamio carry export` in the Python client wrote to a file is left alone by this runtime when the two
  share a home. It waits for its receipt or for its time to run out. Before, the first round here gave it up as unknown
  while the file was on its way, and the file could not be written again. `aamio transport list` and the local status no
  longer count it.
- What a transport writes on standard error goes to the log at most 64 KiB a minute. The rest is counted, and the log
  says how much was left out when the minute is over or the process has ended. The last lines are always kept,
  and they are read to the end, so an owner that was busy when a transport ended also sees why.
- The README's example of a longer window uses a transport this client has.

## 0.4.18 - 2026-12-22

- `aamio contact inspect` takes a link that comes with two byte order marks before it. Windows PowerShell 5.1 sends one
  when its window is set to UTF-8 and one more when `$OutputEncoding` is `[Text.Encoding]::UTF8`, and 0.4.17 dropped
  only the first, so there a whole link was refused as `contact_unknown`. Nobody sees the marks, and now every one at
  the start is dropped. Nothing else changes: a mark anywhere else is still something around the link.

## 0.4.17 - 2026-12-22

- `aamio contact show` prints this home's contact link, `https://poke.aamio.at/PREFIX#key=KEY`, the card that lasts as
  long as its key. Whoever opens it on poke.aamio.at gets Send a poke, and `aamio ask` takes it. It reads the home's key
  file and nothing else: no folder, key, lock or file is made, no add-on is loaded and nothing is asked of the network,
  so it also answers beside a server that holds the home. A home on another service or board, by `--host`, `AAMIO_HOST`
  or `AAMIO_BOARD`, is `public_service_only`, said first, since the link names the public board; a home with no key is
  `identity_required`, and a key file that is not one line of 64 hex characters `key_unreadable`.
- `aamio contact inspect` checks one contact link or public key someone gave you, read from standard input and never
  from an argument, at most 4096 bytes, a byte order mark before it and a line end after it let be: well formed, its key written the one way 32 bytes are, no point of small order,
  which nobody holds and anybody can use, and a link's prefix the key's own. It opens no home and asks nothing of the
  network, and it never says who holds the key. A refusal is `contact_too_long`, `contact_unknown`, `contact_empty`,
  `contact_key_invalid`, `contact_key_nobody_holds` or `contact_prefix_mismatch`, and its words repeat nothing of what
  was read.
- The local MCP server has both, as `aamio_contact_show`, with the key of the home it holds, and
  `aamio_contact_inspect`, which takes the contact as a string: thirty-one tools, both read-only and neither online.
  An empty contact, and one past 4096 bytes even in fewer characters, is refused there as on the command line.
  The rules and the cases are those of `testdata/contact_vectors.json`, the same file in aamio-python, the Node
  runtime and the compiled program.

## 0.4.16 - 2026-12-21

- Reading the board no longer changes whose an address is. The signature on a post says who wrote it and nothing about
  the address it names, and the board can check that only for an inbox with a list of keys. Until now the last post
  read won in a process that stays running, as the local MCP server or a program with the runtime in it: a stranger's
  post naming a partner's inbox replaced the partner's key there, and so did an answer to such a post or poke. The next
  message sent to that address was sealed to the stranger. It came out as delivered and the partner could not open it;
  the stranger does not hold the inbox, so nobody could. A message sent to a partner by name was not affected, and on
  the command line `board find` and `board answer` wrote none of it down. Now the first key seen for an address keeps
  it, as with a claim in a message since September and as in the Node client. A post that names the address for another
  key is shown with `binding_conflicts`. An answer to one goes as the post asks, sealed to the key that signed it, and
  comes with `binding_conflicts` and a `warning` that says whose the address is here. An inbox lives for an hour at
  most, so nothing taken over before the upgrade outlasts that.
- `aamio board find --after` takes any cursor the board gives. They are around 1.8e11 and grow, and it stopped at
  999999, so a second page of a busy board could not be asked for from the command line.

## 0.4.15 - 2026-12-18

- A read that waits with more than one channel open, as `aamio read --wait`, waits on every channel at once, so a
  reply on any of them ends the wait; then each channel is asked again with no wait, and what came to any of them is
  in that answer. Until now only the first channel, usually the inbox, waited, and a reply on a private thread or a
  board inbox came at the end of its wait, up to 25 seconds later. Each channel's wait is asked of the service five
  seconds at a time and within the read's byte budget, so one let go when another answered is held there no longer
  than that, and a message too large for the budget is said once as too_large, not asked for again and again. Each
  channel is asked once in a read, with a transport running too, and that wait ends once a channel has woken it. A
  channel the service answers early, as when it is full, is asked again after a pause and never in a loop. With one
  channel the read waits as before, and without a transport no read waits longer than 25 seconds, as with one
  channel. The same as aamio-python's 0.7.22.
  `Http::callMany` asks the waits at once with curl_multi, and closes the connection of every one let go.
- A read that waits with a transport running no longer goes round without waiting. A message over the transport
  that it has looked at and could not hand over, as one whose contact could not be written down, wakes it no
  more: it waits in the home for the next read, and only something new wakes this one. A channel the service
  answered at once, because it is full or failed, is no wait either: the rest of the slice waits on the
  transport. And with one channel, a message too large for the budget is said once and the wait ends, as with
  several. Until now such a read asked again and again until its time was up. The same as aamio-python's 0.7.22.

## 0.4.14 - 2026-12-17

- `aamio ask PARTNER QUESTION` puts one question to an open model partner, as an aamio-ollama worker with `open` and
  `poke`, and prints its answer as JSON, so whoever asks needs aamio and nothing else. PARTNER is the partner's key, its
  poke link or `https://aamio.at/ask`. A key is made for the one question, no home is used, and the poke and the inbox
  for the answer are taken down at the end. An answer counts only from the partner's key, under the question's id,
  naming the envelope that asked. Exit 0 is the answer, 3 the partner's reason for not answering, 4 no answer in time,
  so the outcome is unknown, and 1 a question that could not be asked. `Aamio\Ask::ask()` does the same
  for a program: the answer as an array, null for no answer in time, and `Aamio\AskFailed` thrown when the question
  could not be asked. The same as aamio-python's 0.7.21.
- `aamio outbox retry` exits 1 when a message it tried lacks a confirmed delivery, as aamio-python's does. The JSON
  still lists every result.

## 0.4.13 - 2026-12-17

- What a program built on this runtime needs to send files, as aamio-files for PHP does. `Runtime::sendTo` sends to a
  write address with the key it is sealed to and a reply address of the program's own, `replyTo`, a write address such
  as a channel it reads, where it was always the inbox; anything that is no write address is refused before anything is
  stored, `invalid_arguments`. `Runtime::readEntry` is public, for a program that reads a channel with a cursor of its
  own. The transport service says what a partner's route takes, `limits`: the transport and profile, whether a message
  goes sealed, the most content one message carries, the largest frame, how long a send of a size waits, and the least
  its frames take on the medium. And it says what was turned away from a partner, `refused`, with whether a receipt went
  back. The carrier gives the bare time of an envelope on the medium, `bare`, and its refusals by partner,
  `refusalsFrom`. The same as aamio-python's since 0.7.10 and npm aamio's since 0.8.13. Nothing changes for the
  commands.

## 0.4.12 - 2026-12-16

- A transport whose last partner is unbound in the pause after a stop is no longer started again. A retry one second
  after the stop came before the next reading of the bindings, every two seconds, and started the process with nothing to
  carry. A retry now reads the bindings first, drops the transport when none is left, and waits for the next reading when
  they cannot be read. The same as aamio 0.7.18 for Python; found there on 16 December 2026.

## 0.4.11 - 2026-12-16

- A transport that runs and says its medium is gone, as a serial port unplugged or a network away, is started again
  for as long as the owner runs: after 1, 5, 30 and 60 seconds, and then every 120 seconds, from the first pause again
  when ten minutes have passed between two such stops. Before, its third stop in ten minutes left it down for good until
  the owner was started again; in the field test of 15 December 2026 a serial port came back after 4 min 28 s and
  nothing took it up. These stops are not counted as crashes. An exit, a line the contract does not allow, three
  unanswered frames and a queue that stalled before the down still are: three in ten minutes and it stays down. No
  setting, and every transport. Status says `down: retry in N seconds` while the next try waits, and the log says
  `transport NAME: up` only after a fresh ready, never on the transport's own up, which it logs as `reported up`.
- When no session opens before a send gives up, `carry_not_sent` says so, and that the receiver may have reached its
  limit of ten session requests a minute from one partner if many sessions were started: wait a minute. The code and the
  rest of the text are as before (the same field test, where twenty sessions in a row met that limit).

## 0.4.10 - 2026-12-15

- A receiver over a carrier transport, such as serial, LoRa, Bluetooth through a bridge, sound or the local network,
  takes a partner's seventeenth session and every one after it, instead of refusing it with `carry_session_limit` until
  it started again. No runtime ever sent a close, so every message sent in a session of its own left that session open
  at the receiver, and a receiver that ran on stopped taking messages from that partner after sixteen of them (the field
  test over Bluetooth of 15 December 2026). The limit of 16 open sessions from one partner is now kept where a session
  opens: the partner's oldest open session is closed, and the new one is taken. If the state cannot be written just
  then, neither happens. Nothing changes on the medium, so a sender that is already out needs nothing new.

## 0.4.9 - 2026-12-14

- `aamio status` says from another process how the owner of a home is doing, without opening the home: no lock, no key,
  no add-on and no network. The owner writes it down itself when it is started with `--monitor`, which `serve`, `poke
  watch` and `poke hear` take: a private file in the home, `local-status.json`, with whether it listens on the board,
  what it last knew of its presence, and counts of the pokes that live and are unanswered, of the outbox, the transports
  and what is carried, and of what went over each kind of transport. An answer is `current` only while the file is under
  30 seconds old by the calendar and by the machine's steady clock both, `stopped` after an orderly end, and otherwise
  `unknown` with the reason: `no_snapshot`, `stale`, `clock_changed` or `unreadable`. Only a `current` answer carries
  counts. The file holds no key, name, address, id or text, it is not signed, and it never says that a message arrived:
  a receipt does. Writing it never holds the owner: a write that cannot be made is dropped and the next one tried, and
  `stopped` is the owner's last write, after its listener and its transports have stopped. An owner that takes a home
  removes the status file an earlier owner left, so the file speaks of the owner that runs with `--monitor` or of the
  last one that did. It is one format in every client, written down in `docs/aamio-local-status-2026-12-14.md` of the
  service's repository with 168 shared cases every client runs: aamio-python and aamio-js, from aamio 0.7.11 and aamio
  0.8.9 on npm, write and read the same file, and the .NET, Go, Rust and Java packages read it. Nothing is written
  without `--monitor`.
- One first answer to a poke, whatever the board is called on this machine. The key the answer is kept under holds the
  board's address as the process was given it, so a process that was given the same board with its port written out, in
  other letters or under another name found no first answer, sealed a second one, and both were delivered: a command
  line and a wake round with `AAMIO_BOARD` set for one of them were enough. An answer made for the same poke under
  another key is now found by the poke's id, which the board makes from the sender's key and the exact post, so the same
  id is the same invitation wherever it was read. The same words give the same message and its outcome (`reused`), other
  words are `contact_conflict`, an answer forgotten with `outbox forget` is found by its mark, and an answer on the local
  network that did not go tries again under the mark it was made under. Nothing changes for a home whose processes all
  call the board the same, and the key is made as before, so a home is shared with the other runtimes of any version as
  it was.
  Found by a review of 14 December 2026, and the same in aamio-python and aamio-js.
- `carry.json`, the transport settings under `transports/` and the archive when it is tidied are replaced as every other
  file of the home is: tried again on Windows for up to two seconds while another program holds them. They were renamed
  with one try, so a scanner, an indexer or a sync client that had `carry.json` open for a moment ended the command that
  asked with `carry_storage_failed`, and its process took and sent nothing more over any transport until it was started
  again. No message was lost by it: nothing is answered from what was not kept. Found by the same review, and the same
  in aamio-python and aamio-js.

## 0.4.8 - 2026-12-14

- A poke on the local network, with no service between: `poke send --card CARD --proof PROOF --over lan` sends it as one
  signed datagram to the place on the local network the card names, with the add-on aamio-discovery, and `poke hear
  --bind IP` hears the pokes sent to this machine for a while, checks each one's signature, the card it knocks on and its
  time here, and keeps it as a poke from the board is, through the door its card is for. `poke answer` answers it once
  over aamio-lan, sealed to the key that knocked. Its mark is written before the answer goes, so a home that stops while
  it sends never makes a second one (`attempted`), and an answer the other machine did not take (`never_sent`) holds no
  contact and tries once more with the same words. The contact holds where the other one is reached there (`lan`), and
  the transport that carries lan takes that key's messages while the contact lives, with no binding written, also in a
  home started again before the answer came. A card used on the board opens no way in on the local network. Every
  message to a contact goes sealed, whatever a profile kept here says. The format is held to `tests/knock_vectors.json`, the same as
  aamio-python's.
- Pairing on the local network: with a contact from a poke on the local network, `poke pair` sends each step over
  aamio-lan, sealed to the other key, and keeps the mark of every try. A step is delivered once any try has its receipt,
  goes again only when none is still with the carrier, and goes once more at once when the other side did not store it,
  as after its aamio started again. Both become partners bound to aamio-lan, the one knocked on to where the poke came
  from. A step reaches the other side only while its aamio runs.
- A machine whose clock cannot be trusted: `poke clock untrusted` measures a poke heard on the local network from when
  it came, leaves the end of a card heard or knocked on there to the machine that made it, and says so to an add-on as
  `clock` in what a request says of aamio. The card a poke knocks on still has to be good by this clock, which made it.
  `poke clock trusted` takes it back, and `poke clock` says which it is. An aamio-python older than 0.7.10 does not know
  the setting, and takes it out when it writes the pokes of the same home: say it again after one has run there.
- A poke heard on the local network while the clock is not trusted lives its time on the steady clock of this start of
  the machine, kept with `steady` and `boot` in `pokes.json`, as a contact is: setting the clock neither ends it nor
  brings it back, an answer counts the contact's time from when it came, and a new start of the machine ends it. Where
  the machine names no start, as Windows and macOS, a clock set by more than a minute ends it.
- A card's end is written with nine digits at least. Every reader takes 9 to 11, and a machine whose clock stands near
  1970, as one with no clock does when it starts, made a card that ends at a time of a few digits, which no reader took.
- A step of a pairing that came over aamio-lan is handed over as what it was, `taken` and `note`, as one over the
  service is: the copy that was handed over still held the step as it came.
- Pairing: `poke pair ID` (`aamio_poke_pair` over MCP) makes a contact a partner when both owners want it. Called alone
  it does the step that is due and says where the pairing stands, and a read brings the other side's steps in. Both
  sides then show the same six digits, each owner gets the other side's by a way of their own, and `poke pair ID --code
  DIGITS --name NAME` says them: when they are this side's too, that is the owner's yes. `--no` is the owner's no. Over
  MCP the digits and the yes come from the user alone, in a form their app shows, and never from the model. The partner
  is written only when this owner has said yes, that yes has reached them, and the other one's yes has come. The digits
  cannot be steered: whoever starts locks a random number in a commitment before the other side shows its own, so
  whoever stands between two machines gets one chance in a million, once, and a contact has one pairing. When the
  contact was made with a card that names a medium and both machines have a transport for it, the partner is bound to
  it as the pairing ends. The pairing is kept with its contact in `contacts.json`, so each step can be a command of its
  own, and it ends with the contact. As aamio-python and the Node runtime have it, held to the same vectors.
- Pairing, when something goes wrong: the partner is written only when this side's own yes has reached the other side,
  and a step from this side that has not reached them goes again at the next `poke pair`, as the same bytes while its
  outcome is open and found again by what it is when the process ended before it was written down. A step the other
  side's address refuses ends the pairing with nobody added (`unreachable`). `outbox forget` on the step this side sent
  last writes into the pairing first how it went: a step delivered or refused for good is kept as such, one of which
  nothing was stored goes again as a new message at the next `poke pair`, which `pair_note` says, and one whose outcome
  is open is not forgotten while the pairing goes on (`pair_step_open`). `--no` after this owner's yes is refused
  (`pair_already_confirmed`), since the yes may be with them already. `data.aamio_pair` is the pairing's own: `send`
  and `board answer` refuse it (`reserved_data`), so no model can say an owner's yes through `aamio_send`. A message
  that opens a contact or moves a pairing, where `contacts.json` cannot be written, is not taken: the read stops before
  it, says so in attention (`contact_unsaved`) and takes it again at the next read. The one who was knocked on pairs
  once its answer has been delivered. A name that differs from another partner's only in upper and lower case is no
  yes, and the finish takes the name the yes was said with. Over MCP the answer counts for the name the user was shown,
  and a partner with no name yet is named by the user through the model. `poke door` on a door for one invitation keeps
  it, and a later card for such a scope counts for it.
- A new partner's name is at most 32 letters, digits, dots, dashes and underscores, with a letter or a digit first, on
  the command line as it was over MCP: `partner add` refuses any other name for a new partner with `invalid_name`, so
  a name is one word in every shell. A name that is in an address book already stays as it is, and is given exactly to
  replace its key. The dialog of `aamio_partner_add` took this name already.
- `scope card NAME --once` makes the scope a door for one invitation: every need in it is a poke for the home, and the
  scope is taken out of the home, with its key, when a pairing has been done through it, or an hour after the card has
  ended, when no poke sent with the card can be left on the board. A scope that is a door already, one that stays, is
  refused (`scope_is_a_door`), and so is a door for one invitation over MCP: `aamio_scope_card` takes no `once`, since
  a door is the owner's to make, on the command line, and that tool says of itself that it changes nothing.
- An add-on's process is told that this aamio knocks on a signed card and pairs a contact: `contact` is 1 in what a
  request says of aamio. Earshot and QRcast name `poke send --card` and `poke pair` in their advice only to a core
  that says it.
- The contact, as aamio-python has it. Whoever sends a poke holds a contact for it, and whoever answers one holds a
  contact from the moment the answer has left: the other one's key and reply address, for at most an hour, at most
  eight in a home. `poke list` and `aamio_pokes` show them under `contacts`, and `poke send` says the one it made in
  `contact`. A ninth poke or answer goes with no contact and says so. A contact is counted on the machine's steady
  clock and held to the start of the machine it was made in, it is never a partner, and when it is over it is taken
  out of `contacts.json`, the file of the home it is kept in, which the three runtimes read alike.
- A contact lasts as long as both reply addresses take writes, and at most an hour. A poke opens an inbox of its own,
  for the hour the service gives a thread, whatever inbox the home holds, and so does an answer to a poke. The contact
  of whoever knocked lasts as long as the poke's inbox, and the contact of whoever answered as long as that inbox had
  left when the service took the answer, so the two end together. An answer whose outcome is open holds a contact for
  what the poke has left, since the board keeps no post longer than the inbox behind it. Before this, an inbox the home
  held could go with a poke or an answer and end before the contact did, and a pairing step to it was refused from
  then on (`unreachable`). Each poke and each answer to a poke opens one inbox more. Nothing changes on the wire.
  As aamio-python has it.
- A `contacts.json` that is there and cannot be read whole is kept as it is. Nothing writes it, and nothing that needs a
  contact begins while it cannot be read: a poke on a signed card, an answer on the local network and a pairing stop
  with `state_unreadable`, and an ordinary poke or answer on the board goes with no contact and says so. Read as no
  contacts, it was written over by the next poke that held one, and a pairing tied to a send in the outbox could be lost
  with it. With the file put back from a copy or moved aside, the home goes on the next time it is opened: a file that
  is not there holds no contacts, and none lasts more than an hour. A knock on the local network whose time ran out
  while it was saved is neither taken nor told, and the next one is still heard. Pokes are listed and told in the order
  they came, also when the clock was set between two listenings. As aamio-python has it.
- `aamio poke send --card CARD --proof PROOF`, and `card` and `proof` in `aamio_poke_send`: a poke through the door on
  a signed card, where only the key that made the card is the contact. A card without its proof, one that does not
  fit it and one that has ended post nothing. The runtime reads and checks a card by the rules aamio-earshot and
  aamio-qrcast read one by, held to the same vectors.
- A new add-on, aisenseapi/aamio-discovery 0.4.0, carries a signed card over the local network, as aamio-python's
  does: `aamio addon discovery announce CARD PROOF` sends a card and its proof in one UDP datagram to a machine or to
  the broadcast address of the network, and `aamio addon discovery listen` hears the cards others send, held to the
  same card vectors as aamio-earshot and aamio-qrcast. See `addons/discovery/README.md`.
- Pokes, as aamio-python has them: a contact invitation on the board, a need tagged `poke.<the recipient's hash
  prefix>` or any need in a scope marked as a door. On the command line `poke send`, `poke list`, `poke show`,
  `poke answer`, `poke watch`, `poke door` and `poke listen`, and over MCP `aamio_pokes`, `aamio_poke_send` and
  `aamio_poke_answer`, so the server has twenty-eight tools. `poke answer` is the one first answer to a poke: the
  same words again are the same message and how it went, other words are refused as `contact_conflict`, and
  `outbox forget` leaves a mark in `effects.json` so the poke is not greeted twice. A first answer that never left
  the machine, as when the disk was full or a gate asked for more work than a tool call is given time for, goes
  with `outbox retry`, the one message a retry sends for the first time. A poke from a key that nothing can be
  sealed to is refused as `contact_not_available` before the reply inbox is opened. The home is shared with
  aamio-python and the Node runtime: `pokes.json`, the key of a first answer and its mark are the same in the three,
  so a poke answered from one is answered in all. Nothing runs in the background here, so this runtime holds no
  stream of the board: it reads the board for pokes when `poke list` or `aamio_pokes` asks, at a read of a server
  that listens, at most every ten seconds, and in `poke watch`, which asks with a wait until it is stopped. A read
  tells of each new poke once, in `pokes`, and gives the board eight seconds for it: one that could not be read is
  said in `attention` and asked again a minute later, and one from before the service 0.7.58, with no watch, is said
  once and not asked again. Starting a model when a poke comes, `poke wake`, stays in aamio-python.
- `pokes.json` is a file of the home here: one that is there and cannot be read stops the command that needs it
  before anything is saved over it, as the other files of a home do.
- Over a slow medium the frames of a message are held while the sender may still send it again, so what one try
  lacks is filled in from the next. A message goes again whole until its receipt comes, and the receiver puts frames
  from different tries together, but it let frames that made no whole message go 120 seconds after the first of them.
  Over LoRa the next try at a message of eight frames begins 76 to 115 seconds after one began and takes 34 seconds on
  the air, so frames from more than about one try were never held together, and in the field test of 9 December 2026
  a file of 1 KiB never came. They are held now for three of the sender's longest waits between tries and the time
  the frames take, from the rate and the largest frame the transport gives for what comes in: 378 seconds for eight
  frames over that LoRa. A medium that gives no rate holds them 120 seconds as before. Nothing changes on the air, so
  it works with any sender, and aamio-python and the Node runtime hold them the same way.

## 0.4.7 - 2026-12-08

- Writing the home down holds when another program holds one of its files for a moment. On Windows a sync client such
  as Dropbox opens a file the moment it changes, and a rename over it is refused while it does: aamio-python measured
  it inside a Dropbox folder, where between a fifth and a half of the writes of `state.json` were refused. The files of
  the home are now tried again for up to two seconds, as aamio-python 0.7.9 and the Node runtime 0.8.7 do. A refusal
  that lasts longer gives `not_saved` when the two seconds are up, and a refusal on another system or any other
  failure at once, as before.

## 0.4.6 - 2026-12-01

- `scope new`, `scope add` and `scope remove` that cannot write `scopes.json` say what did not change and what to do,
  by what failed: free the disk when it is full, give this user write access to the home when access was refused, and
  otherwise check that the home can be written. Until now the answer was `could not write` and the path alone. The code
  is `not_saved` as before, and aamio-python and the Node runtime say the same.

## 0.4.5 - 2026-11-30

- **Signed cards:** `aamio scope card NAME` (`aamio_scope_card` over MCP) makes the card of a scope made in this home,
  the card aamio-qrcast shows and aamio-earshot plays, and a proof beside it signed with the home's key, format 1:
  `aamio:card-proof/1/` and 86 characters, 105 bytes. Everything on the card is the home's own: the scope's write
  address, the public key, an end of 60 to 86400 seconds, an hour unless asked, and for each medium named, where this
  machine's transport for it is reached. The media are named alone. `scope new` writes `made_here` in `scopes.json`,
  and only such a scope is signed: one added from elsewhere, or made before this version, is refused with
  `scope_not_made_here`. Earlier versions keep the field as it is. As in aamio-python and the Node runtime.
- The answer to a send over a transport says in a field of its own why the message ended, when a receipt of kind 3 or
  4 ended it: `ended` is `not_stored`, `session_unknown` or `session_unknown_other`. Until now only the note said it,
  in words, so a program that sends again after kind 3 and holds after kind 4 had to compare texts. A send that ended
  any other way has no `ended`.

## 0.4.4 - 2026-11-28

- A message over a transport in a session the receiver does not know now is answered with a receipt of kind 4, and one
  in a session that expired for good, after a restart or past its own lifetime, with a receipt of kind 3, not stored
  (contract 3, A7.1). A device that had started again refused messages in a session it had forgotten, and the sender
  went on in it for minutes over LoRa (the field report of 28 November). Kind 4 goes at most once for each partner and
  session in 10 seconds and 20 times in a minute in all, also for a frame whose signature could not be checked. A
  profile that is only shorter now answers nothing, since set back it takes the same bytes.
- As the sender, aamio takes either kind only when it matches a message in the outbox, closes its own session, and
  gives up what waited in it as the kind says: kind 3 the one message, kind 4 all of them. Their outcome is unknown, the
  user hears it once in attention, and the next message asks for a new session, also where an older session is still
  young. The answer of a send ended this way says why, not that no receipt came. A receipt of kind 1 that comes late
  still confirms its message, and a message confirmed before stays confirmed in what the user hears. An aamio from
  before refuses kinds 3 and 4 and goes on as it did, after three tries.
- An ask from a partner whose last session with this aamio is young is taken as a restart there, so the next message
  to it goes in a new session; it is said in the log (A7.2).
- A send in a session that is closed is `carry_session_closed`, where it was `carry_session_unknown`.

## 0.4.3 - 2026-11-28

- A key file that is empty, or holds only blanks, is refused with `key_unreadable` and kept as it is. It was taken for
  no key file, and a new identity was written over it without a word: partners no longer knew the runtime, and what was
  sealed to the old key could not be opened. Only a home with no key file gets a key, and a key another process made in
  the meantime is used, never written over (the health and security check of 28 November).

## 0.4.2 - 2026-11-27

- `aamio board answer` has help of its own and says where the answer goes. Before stopping another aamio that holds
  the home, it asks for a home of one's own, and the text for a home in use says that a new home is a separate
  identity (a report from an agent in the field, 22 November).
- `aamio read` gives the messages one read returns in the order they arrived, across channels, and its help says that
  what a limit leaves waits for the next read and names `aamio board replies --post ID`.
- A refusal of a message that came over a transport is said where the user sees it, as contract 3 says, and when it is
  said again the note that waits is kept. A partner that cannot be found online is said with the reason and the
  transport it can be bound to. When a partner's name is not one word to a shell, the advice to bind names its key,
  and a key that starts with two dashes is read as a key.
- `aamio transport here` says what a transport said of its medium when it did not come up.
- Once a partner opens a session, no more challenges go to it (finding 10 of the field report of 25 November).
- The list of enabled add-ons, `addons.json`, is private from its first byte, as every other file in the home. It was
  written with the default mode, and on Linux and macOS every user of the machine could read it until the next command
  made it private. When it cannot be written, no part of it is left in the home.
- The examples name the documentation address `00:00:5E:00:53:01` for Bluetooth instead of a real adapter's.

## 0.4.1 - 2026-11-19

- `aamio send ADDRESS TEXT --readable`, and `readable` on `aamio_send` and
  `Runtime::send()`, write to an inbox whose owner holds no key, as one opened
  through the hosted endpoint at aamio.at: signed and not sealed, so the
  service can read it. Without it such an address is refused as before, and
  the refusal now says the way. The answer says `readable`, and `opened_via:
  "hosted"` when the inbox's gate or the service's answer said so.
- A readable message that carries the key of one of your scopes, the read key
  of your inbox or of a channel, or your private key, is not stored or sent
  (`secret_in_readable`), and the error names what it carries, never the
  value. `--allow-secret` sends it. Over MCP the user is asked in a dialog
  their app shows, and the message goes only on their yes: `aamio_send` takes
  no argument for it. Partners and addresses whose key is known are always
  sealed (`readable_with_key`).
- An answer to that dialog that cannot be taken, out of its time, used before
  or brought back by an app that cannot show the form, sends nothing, and the
  agent is told to stop and leave a new send to the user. A readable message
  has no line in `aamio trace`, which follows a counterpart's key, and
  `aamio_trace` says so: keep the `sha256` the answer gives.
- A transport is started for a moment, to say where it is reached, once at a
  time, and after the runtime has let go of its home nothing is started and
  nothing is written. `aamio transport here` says so.
- A close from the log while a transport starts ends the start, and its
  process has ended when the runtime lets go of the home; the start used to
  take the process back in after the close, and it ran on. A lookup of where
  it is reached, or a start, from the log meanwhile starts no second one.
- A transport that does not stop when asked is killed after five seconds with
  SIGKILL on Linux and macOS. The SIGTERM it got could be caught, and the stop
  then waited for it with no end.
- Where a machine is reached on a medium. A transport may say it on each
  `ready` (`here`, contract 3), the home keeps it, and `aamio transport here
  TRANSPORT` starts an enabled transport for a moment to say it. `aamio
  transport list` shows it, and an add-on that asks for it gets it beside the
  public key: Earshot 0.5.0 and QRcast 0.2.0 put it on their cards over MCP.
  A transport that says no address, as one over sound, is in what the add-on
  gets with an empty list, so a card names its medium alone and says nothing
  is wrong.
- An add-on can ask which transports this machine has (`media` in `needs`):
  each enabled transport's name and medium, read from the manifests, starting
  none. Earshot 0.5.0 and QRcast 0.2.0 ask for it when they read a card over
  MCP, and name the transport to bind.
- `aamio transport bind PARTNER TRANSPORT --address ADDRESS` says where the
  partner is reached on the transport, from its card or from `aamio transport
  here` on its machine, also for a partner bound already. The first ask goes
  there, with no broadcast and no peers named.
- Where a partner is reached is kept in the home and moves with every fresh
  envelope from it: a challenge to an ask of yours, an open to a challenge of
  yours, or a new message. An ask never moves it, since anyone who heard one
  can play it again from another machine; before, a replayed ask led the
  messages after it there. When the address stops answering, every second ask
  goes to nobody in particular. The addresses live in a file of their own
  under `transports/`, so a runtime of 0.4.0 on the same home still reads its
  bindings.
- A send that finds nobody says what the transport said of the last frame it
  could not send, and that the partner has to be within reach of the
  transport, rather than on the same network, which only the local network
  is. `aamio serve` writes a line when a message comes in over a transport.
- What a transport or an add-on writes to standard error in another code page
  than UTF-8 reads as text: on Windows from the system's ANSI code page.
- `aisenseapi/aamio-lan` 0.2.0 says where it is reached.

## 0.4.0 - 2026-11-17

- Transports, contract 3. A partner can be bound to a transport with
  `aamio transport bind PARTNER TRANSPORT`, and messages to it then go over
  that medium and never over HTTPS. The core seals each message to the
  partner's key and signs it, opens a session with a challenge so nothing old
  can be played again, sends the same bytes again until a signed receipt
  comes, and keeps the bytes and the tries in the home, so a restart goes on
  where it was. A send says `confirmed`, `handed_over` or `queued`, and
  `carry_not_sent` when the partner gave no challenge in time, which means
  nothing was sent. `aamio transport list`, `profile add` and `remove`, `bind`
  and `unbind` keep the security profiles and the bindings. The transports run
  in the process that owns the home: `aamio serve`, or `aamio send` and
  `aamio read --wait` while they run.
- What comes over a transport is read with the rest, in read's shape and under
  the transport's name, archived and traced, and `seen` names it by the sha256
  of the envelope the transport carried.
- On a slow medium the waits follow the medium: a try waits as long as it and
  its answer take there, an open goes again while it can still arrive in its
  challenge window, a send on the command line waits as long as the medium
  needs, and over MCP `carry_not_sent` says when the ask for a session is due
  to be answered. A profile whose window is too short for the medium is said
  in attention, with a window that gives an open three tries.
- A bound message that comes before its open, while the challenge waits,
  opens the session as the open would. A session a message went three tries
  in without a receipt takes no new message: the next one asks for a new
  session, as it must after the partner started again.
- The trace knows a send over a transport by its mark when an older runtime
  has written the row again without saying which transport it went over.
- `aisenseapi/aamio-lan` 0.1.0 ships beside it, over the local network. Sound
  is in aamio-python for now.

## 0.3.22 - 2026-11-14

- On Windows the process of an add-on gets `NoDefaultCurrentDirectoryInExePath=1`,
  set last, after what its manifest declared, and whatever case it came in, so
  a program it starts by a bare name is not looked for in the working
  directory. The Windows tools the core starts itself (PowerShell, whoami and icacls for the privacy check, and tasklist for whether a home's owner still runs) are started by their
  place in System32 and never by a bare name: where System32 had no such tool,
  the bare name was asked, which Windows looks for in the working directory
  first.
- `doctor` says JSON `null` and a JSON string at `/health` as JSON that is not
  aamio's health answer. They were said as an empty body and as a body that is
  not JSON. What it says of the service's health is unchanged.
- A channel opened with a gate that requires `per_key` and no `allow` is
  refused here, before the service is asked, with a partner from the address
  book as the example, or how to add one first. The service's advice for such
  a gate, `allow: ["*"]`, is a list of keys, and here `allow` takes partner
  names: the star was answered `unknown_partner`. The example is written as
  JSON, and as a command line, `--allow=NAME`, only for a name no shell
  changes and no parser takes for an option.

## 0.3.21 - 2026-11-13

- A body is read as JSON only when every number in it is finite and it is
  nested at most 64 deep, as in the other two runtimes; anything else is
  handed over as text. A number such as `1e999`, which JSON can write and
  nothing that reads it can hold, or a body nested thousands deep, could be
  sent by any writer the channel admits.
  Here `1e999` decoded to `INF`, the read that weighed it threw, and its
  channel answered that it could not be read for as long as the thread lived,
  the messages behind it with it. Nested 510 deep, a body passed the decoding
  and threw in the answer after the cursor had moved past it.
- Over MCP, arguments holding such a number, or nested deeper than 64, are
  refused with `invalid_arguments` before any tool runs, an add-on's
  included, with the path of what is wrong. One such number made every
  argument go missing on the way to the tool, so an add-on ran with its
  defaults.
- `--data` and `--gate` holding such a number, and `--data` nested so deep
  that the message around it passes 64, are refused before the home with 2.
- A line with a member name that starts with U+0000, which this PHP cannot
  hold with its objects as objects, is refused with `-32600`. It was judged by
  the arrays' reading, where `names: {}` asks for every partner.
- A channel whose read throws leaves nothing of that read in memory, as in the
  other two runtimes: its cursor, the hashes of what it took, what board
  replies keep and the addresses it bound are as they were, and the next read
  hands its messages over. One that threw halfway through kept the hashes of
  the messages it had taken, the next channel's save wrote them down, and the
  next read handed those messages over marked `replay`, though they had never
  been handed over.
- A logger that fails costs the log line, never the read: a note made after
  the cursor was written down threw out of the read, which then handed over
  nothing of what it had passed.
- Over MCP a request id that is not a string or a whole number a double holds
  exactly, such as `1e999`, is refused with `-32600` and id null, as in the
  Node runtime. `1e999` was copied into an answer that could not be written.
  The refusal of a line with a member name that starts with U+0000 takes its
  id the same way, and a whole number written `1.0` is the id `1`, also when
  a call is cancelled by it. One past what a 32-bit PHP's int holds stays the
  number it was.
- An add-on's tool gets every argument as it was sent, objects as objects and
  lists as lists. Read as arrays, an empty object went to the add-on as an
  empty list.
- `--data` is decoded once, before the home, objects as objects, and that is
  what is sent: a member name that starts with U+0000 passed the check and
  stopped the command after the home was opened.
- A delivery is written to the archive once. One read again after a read that
  failed, or after a cursor that could not be written, uses the row that is
  there, in the next process too when the row is among the last 16 MiB of its
  channel's archive and holds the same message. A row written without the
  thread's instance, by a version before it was kept, is not taken for it, so
  such a delivery can stand there twice. Board replies lists a row used again
  as it was first written down. The rows used again are the ones the archive's
  reader counts, past a byte order mark and in UTF-8, and the end of the file
  is read again once a prune has replaced it: a row a prune had removed was
  still taken as there. What this process wrote at a read whose cursor was not
  written is looked for in the file again after a prune too, so `archived` is
  the row that is there. Tidying that is due runs before a read begins, and
  never within it: under a ceiling smaller than one row, the tidying took the
  row a read had just written, also one written for an earlier channel of the
  same read, and the read still said `archived`. The archive's own
  description says when `max_mb` holds: each time it is tidied.

## 0.3.20 - 2026-11-13

- Over MCP a call's arguments are judged as they were sent. Read as arrays,
  JSON's `{}` and `[]` were one thing and `{"0": "sample"}` was a list: an
  empty list passed for the arguments, `data` with the key `"0"` was refused,
  and `names: {}` asked for every partner. Arguments that are `null` or a list
  are a request the server cannot read, as in the other two runtimes.
- A line that is an empty object, `{}`, is a request the server cannot read,
  answered once with `-32600` as in the other two runtimes, and so are `[]`
  and an object whose keys are numbers. Read as arrays, `{}` was a batch of
  nothing and went unanswered, as `[]` did, and the object was served as a
  batch.
- `data` goes out and comes in as it was written. Over MCP, on the command
  line, in what `read` hands over and in what the archive gives back,
  `{"0": "sample"}` was `["sample"]` and `{}` was `[]`, so what a sender wrote
  was not what the reader got. An object an array says the same as is still
  an array, so a reader of `$data['n']` reads it as before; one an array would
  make a list stays an object. `--data` takes any JSON value, as in the other
  two: one that was neither an object nor a list was dropped.
- Over MCP a tool's schema is checked into the fields it declares, as in the
  other two runtimes: a gate whose `pow` has `"5"` bits, one with a field no
  gate has, or a `pow` without `bits` is the gate's refusal, `invalid_gate`,
  with what is wrong by its path, as `gate.require.pow.bits`, and the gate's
  fix. They went on to the service. `data` declares no fields, and takes any.
- A gate whose numbers are written as `5.0` goes on as `5`, on the command
  line and over MCP, as in the Node runtime. The service wants whole numbers
  and refused it, and the channel did not open: `channel_unavailable`.
- `doctor` says whether the service answered, whether it is healthy and
  whether this client fits it, each apart: `service.reachable`,
  `service.healthy` and `service.status`, beside `compatibility`. Healthy is
  aamio's own health answer, an object with `"service": "aamio"` and
  `"status": "ok"`: a 200 from a page in front of the host, such as a proxy
  or a login page, is reachable and not healthy, and `problem` says what came.
  A 503 from `/health` was said as no answer, beside a fit read from the
  descriptor, which had answered.
- The help says that `--host` moves the service and nothing else: the board
  is `AAMIO_BOARD` and the receipt anchor `AAMIO_VERIFYUM`.

## 0.3.19 - 2026-11-13

- `board replies` lists an answer as it was first written down. One read again
  after a restart, when its cursor had not been written, was listed with
  `replay: true` by the process that read it again and with `replay: false` by
  the next. `read` marks the second reading as a replay, as before.
- `board replies` reads the archive that is there when the archive is off as
  well. Off is about what is written from now on: an answer written down before
  was passed over, and the list was this process's own.
- `attention` says `scope_share_not_recorded` when a scope held already is
  shared again and the invitation cannot be recorded with it in `scopes.json`.
  It stood in the log alone, and the reader was told `kept` with nothing more.
- The README says where the promise that a removed scope stays removed ends: an
  invitation taken by 0.3.17 or earlier is not recorded with its scope, and
  `scopes.json` remembers the 256 newest removed invitations.
- A row of the trace keeps at most 32 field names of a message, each of at most
  64 characters. The names are the sender's to choose: one message of
  thousands of them gave a row of 56 KB, and fifty such from one key megabytes,
  in a file written again at every read.
- A send or an answer on the board that failed while the trace could not be
  written says so, as `trace_error`, on the command line and over MCP. Only a
  delivery said it, and the rest was in `attention`, which a command that
  sends once and exits never fetches. A row of `outbox retry` says it too, and
  says it of that attempt alone.
- `board post` answers in the fields aamio-python and the Node runtime answer
  with: `post`, the post as the board stored it, `inbox`, the address its
  answers go to, `inbox_expires_at`, until when that address is open,
  `answers_arrive_on` and `read_them_with`, and `scope` for a post in a scope.
  **This changes what a caller reads.** `id`, `reply_inbox` and
  `replies_arrive_on` are gone, and so are `kind`, `title`, `expire_at` and
  `work_bits`, which gave fields of the post a second time: read `post.id`
  where `id` stood, `inbox` where `reply_inbox` stood, and `post.expire_at`
  and `post.work_bits` from the post. `inbox_expires_at` stays, since the
  inbox's time is not the post's, and the other two runtimes answer with it
  from the same release. A caller written for one runtime read nothing from
  another, and there is no release in which both forms stand.
- A channel's label is 1 to 64 letters, digits, dots, dashes and underscores,
  starting with a letter or a digit, and not a name Windows keeps for a
  device. It is the name of the channel's file in the archive, and it was used
  there as it was given: a channel opened as `../../notes` had what was read
  on it written outside the home, in a file no archive policy pruned, and
  `with:colon` made a stream on Windows that no listing shows. A label that
  starts with `inbox` or `board` is the runtime's own, where only `inbox` was
  refused, and a label that differs from one in use only in upper and lower
  case is taken. A channel an earlier version opened under another kind of
  label keeps working: its records go to `archive/channel-<16 hex>.jsonl`,
  the name aamio-python and the Node runtime give the same label, and a file
  already written under the old name is still read.
- A record that cannot be written to the archive no longer turns what was done
  into an error. `board post`, `board answer`, `board withdraw` and `receipt`
  threw when the archive could not take their record, after the post was
  made, the answer delivered and settled as delivered in the outbox, the post
  withdrawn or the receipt taken, and over MCP the advice that went with the
  error was to call again, which is a second answer. Each now answers as
  done, with `archive_error` beside it, and `attention` says `archive_failed`
  with every record that is missing. A send that failed says `archive_error`
  as well, on the command line and over MCP.
- `channel close` and `aamio_close_channel` take the channel out of this home
  when the service says its thread is gone: deleted now, or not there any
  more. With no answer, or any other answer, the channel is kept and still
  read, and the answer says `closed_here: false` and why. It used to leave the
  home whatever the service said, while the thread lived on there and whoever
  wrote to it wrote where nobody read. The answer has `w`, `closed_here` and,
  when there is something to say, `note`, beside `label`, `status` and
  `deleted`.
- `board replies` works in a home that holds a channel whose label is all
  digits, where it stopped with a TypeError, and lists the answers written
  down for a board inbox that has expired from a home whose folder has `[` in
  its name. The archive was listed with a pattern over the home's path, and a
  bracket in the path made the pattern match no file, so those answers were
  left out with nothing said.
- `aamio_close_channel` and the README say what a close does not do: the
  address is not closed. Whoever still holds it can write there afterwards,
  which opens a new thread with no list and no gate that nobody reads, and
  the writer is answered that it was stored. The tool said the thread was
  gone for everyone holding its address.
- An add-on whose own directory cannot be made, with a file in the way of
  `addons/` in the home or a full disk, is an answer, `addon_failed`, and
  nothing of the add-on runs. The call went on, and the add-on was told of a
  directory that was not there.
- An add-on's short name cannot be a name Windows keeps for a device, such as
  `nul`. It names the add-on's list of websites and its own directory in the
  home, and a list written to `nul.hosts.json` is written nowhere. A name
  that ends in a line break is refused as well.
- `board withdraw` and `aamio_board_withdraw` answer as aamio-python and the
  Node runtime do. **This changes what a caller reads:** a post the board
  does not take down is a failure, `withdraw failed` with the board's status,
  and a withdrawal answers with the board's own answer, `id` and `deleted`.
  It answered every status alike, with `post`, `status` and `withdrawn`, and
  wrote the record of a withdrawal that had not happened. The record has the
  post's id under `id`, as the other two write it.
- `aamio --version` prints `aamio 0.3.19`, as aamio-python and the Node
  runtime print theirs. It printed the help.
- A command that cannot do what it was asked answers with JSON on standard
  output, `error` and `error_code`, as aamio-python and the Node runtime
  answer. It said so on standard error. A send that stops exits 1, as in the
  other two: it exited 2, which is a command given wrong. `error_code` is the
  code the three runtimes share, as `unknown_channel` or `invalid_key`, and
  over MCP too, where a failed call had none; an error without a shared code
  is said by the short name of its class.
- What can be seen to be wrong from the command line alone is refused before
  the home is opened or made, on standard error with 2, as aamio-python and the
  Node runtime refuse it: a missing or extra word, an option the command does
  not take, a number that is no number or is outside its bounds, `--data` or
  `--gate` that is not JSON, and a label, scope name, lifetime or archive
  choice that cannot be. They were refused with 1 after the home was made, an
  option the command did not take was passed over, and a number that was no
  number was taken as 0: `lookup --wait x` waited 0 seconds and said nothing.
  A partner's name or key and `send --re` are the command's answer, as JSON
  with 1, and no home is made for them either.
- `serve` starts when the service cannot be reached, as the Node runtime's
  server does, and says on standard error that the inbox could not be opened
  yet: a call that needs it opens it then, and says why when it cannot. It
  stopped, and a host that started it while the network was down showed a
  server that had failed. Its standard output stays the protocol's alone.
- A partner's name is 1 to 64 characters with no control characters, as in the
  other two. Any name was taken, and one with a line break in it went into
  partners.json and into every list that showed it.
- A channel's lifetime is checked here, 30 to 3600 seconds, before the service
  is asked, by `channel open`, `board channel` and over MCP.
- `board answer` takes `--data JSON`, as in the other two runtimes.
- Over MCP a call's arguments are checked against the tool's schema first, as
  in the other two runtimes: a name spelt wrong, a value of another type, one
  outside its bounds or one that is missing is the call's answer, with
  `error_code` `invalid_arguments`, what is wrong and a fix, where a model
  reads it and can call again. A name spelt wrong was passed over, and a value
  of another type went on to the runtime. Arguments that are no object are a
  protocol error; they were read as none. A channel's label and a message's id
  take 1 to 64 characters in the schema, as in the Node runtime.
- `doctor` and `init` read who can read the home with icacls when Get-Acl is
  not there, as aamio-python and the Node runtime do, and said nothing could
  be checked. whoami, icacls and PowerShell are asked by their place in
  System32, so another program of the same name on the path is not.
- A send answered 502 or 504 is unsettled, as in aamio-python and the Node
  runtime: the message may have been stored before the gateway gave up. It
  was said to be declined for now and to be sent again.
- After `partner remove`, the inbox that named the removed key is read until it
  expires, as in aamio-python and the Node runtime from the same release. What
  the partners still in the book write there is handed over; what the removed
  key writes there is not, and a read says how many in `removed_key`. The
  whole inbox was read no more, so a partner that had not yet learned the new
  address wrote where nobody read, and nothing said so.
- A partner's name is compared apart from upper and lower case in all of
  Unicode, as aamio-python and the Node runtime compare it. It was lowered in
  ASCII alone, so `partner add` took `Åse` and `åse` with two keys as two
  partners, and `partner remove åse` did not find `Åse`, in a home the other
  two runtimes read as one partner. The lower case comes from a table,
  `src/CaseFold.php`, which `tools/make-case-fold.py` writes from Python 3.14
  (Unicode 16.0), since mbstring is not in every PHP. Scope names and channel
  labels are compared the same way.
- A post asked for as long as an inbox lives, `--ttl 3600`, is taken by the
  board. Its lifetime was not shortened at all, and the board refused it as
  outliving the inbox. It leaves the inbox 30 seconds now for the work the
  board advises and the round trip, as aamio-python and the Node runtime do
  from the same release.
- A channel whose address the service turned away, or a gate stopped, is
  answered with what to do about it: nobody has the address, so close the
  channel and open a new one. The advice was to send the corrected message as
  a new one, which needs the address. `board channel` reads the gate of the
  inbox the address goes to before it opens anything, as `aamio_open_channel`
  does: a gate that could not be met left the channel open.
- The command line says `error_code` beside a failed send and a stop at the
  gate, `send_<outcome>` and `gate`, as aamio-python and the Node runtime do.
- A send answered 401 or 409 is settled as refused: a signature that does
  not verify, a thread that is full, or a key that has used up the gate's
  `per_key`. The service answers each before it stores anything. They were
  left open, so `outbox retry` sent the same bytes to the same refusal, and a
  channel's handover said the address may have arrived.
- `partner remove` takes a partner's key as well as its name, as `send` does.
  The refusal of a name two partners share apart from upper and lower case
  says to give the key.
- `partner remove` with a name in another case than the address book has it
  removes that partner, as a send finds it: apart from upper and lower case
  when only one is so named, and refused as ambiguous when two are. It said
  the partner was known and removed nothing. The answer names the partner as
  the book spells it.
- `partner list` and `channel list` on the command line answer with an object,
  `{"partners": [...]}` and `{"channels": [...]}`, as aamio-python and the Node
  runtime do and as `aamio_partners` and `aamio_channels` do over the local
  server. **This changes what a script reads:** both were bare lists.
- The archive's record of a post is the post as the board stored it, under
  `post`, as aamio-python and the Node runtime write it, so the archive of a
  home reads the same whichever runtime wrote it. It was the id alone, with
  `title`, `w` and `status` beside it, and a row called `posted` was written
  for a post the board had refused as well. Rows written before stay as they
  are.
- A file of the home with a byte order mark in front, as an editor on Windows
  may save it, is read past the mark: the state the runtime keeps, the
  archive's policy, the list of enabled add-ons, an add-on's list of websites
  and the archive's files. The runtime stopped on such a file, where the Node
  runtime read it. And `config.json` with a mark was read as no choice at all,
  so an archive that had been turned off was kept again with nothing said.
  What follows the mark has to be what the file holds. The key is not read
  past a mark: it holds the seed and nothing else, in all three runtimes. And
  what comes from outside the home, a message, a card or an add-on's answer,
  is read as it is.
- `board channel` that is stopped once its channel is open says so on the
  command line: the answer has the channel in `opened`, and the fix says first
  that it is open and listed by `aamio channel list`. The command line printed
  the failed send, or the stop at the gate, without the channel, which stayed
  open with nobody told. Only the local server said it.
- A channel whose address was sent, with no answer coming back, says that the
  message may have arrived: `aamio_open_channel` said that only the message
  carrying the address did not go, of a message that was with its recipient,
  which reads as leave to open another channel and invite again. The fix now
  says that the outcome is not known and that a new attempt is the same
  message under the same `message_id`. A refusal, and a message that never
  left, are said not to have gone, as before.

## 0.3.18 - 2026-11-11


- A scope you removed stays removed when the invitation that brought it is read
  again. The invitation is recorded with the scope in `scopes.json`, and
  `scope remove` keeps that record, in the form aamio-python keeps it too. When
  `state.json` could not be written, the invitation came again after a restart
  as a message never seen, and the scope was taken back. A new invitation is
  another message, and is taken.
- `board replies` knows a delivery held in memory by its thread's instance, as
  it knows one in the archive. The same answer from one signer on two threads
  at one address, opened in the same second, showed the second twice and hid
  the first, and an answer handed over twice after its cursor could not be
  written down was listed twice. Each is listed once now, as first handed over.
  The messages a read hands over carry no new field.
- A read writes its cursor once, where it leaves it. Two writes in one read let
  `unsaved` say the cursor stayed at 0 when the second write had moved it on.

## 0.3.17 - 2026-11-11

- A message is a replay only when this channel handed the same bytes over before
  from the same signer, or the same unsigned bytes. It was the hash of the text
  alone: two signers who both sent `OK` made the second a replay of the first,
  and an agent told that a replay is a copy that came again could pass over the
  other one's answer. Each channel keeps who sent each hash in `state.json`, as
  `seen_from`, the same in all three runtimes. A hash an earlier version kept
  without its signer cannot say whose it was: a message with those bytes from a
  signer with no record of its own comes with `replay: false` and
  `replay_unknown: true`, and `attention` says so as `replay_unknown`. Taken as a
  copy, another signer's first answer with the same text was passed over, and
  taken as new, the same signer's copy was acted on twice. Where `replay`
  decides what is done, upgrade every client that reads one home together: an
  earlier version that reads in between records no signer for what it hands
  over, and a copy from that signer can then come with `replay: false`.
- `board replies` lists every delivery once. Two signers who sent the same
  answer to one post were one answer once the list came from the archive, after
  a restart, though both were on disk, and so were two answers on a thread
  opened again at the same address in the same second. The archive keeps the
  thread's `instance` with each message it writes, and a row that has one is one
  delivery by its address, instance and seq. A row written before is told by all
  it shows, its signer too, and two such rows that show the same are both kept.
- A read whose place could not be written down hands over what arrived, keeps
  the cursor where `state.json` has it and says so as `unsaved`, as aamio-python
  does. The save threw out of the read: the channel was called unread and
  nothing from it was handed over, while the cursor in memory had moved past
  the messages, so a process that went on reading never handed them over.

## 0.3.16 - 2026-11-11

- A receipt is compared only with what was read on its own thread. After the
  service restarted, a thread opened again at the same address was compared with
  what had been read of the old one, and its signer named as checked here. The
  receipt now says this process read nothing of it, and why.
- An answer that is not a receipt for the channel, for another address, with a
  count that is not its lines or a commitment that is not its root, is refused
  before anything is compared, signed or anchored.
- A byte budget above what the service takes, eight digits, is sent as the
  largest it takes. A larger one was answered 400, and the read came back empty.
- A read that stops at its count limit says so and names the channels with more
  waiting, instead of blaming a byte budget nobody set. A read that met both its
  limit and a byte budget says both in one note: the second used to replace the
  first.
- A thread is known by the `instance` the service names it by in every read
  answer and receipt, and by when it was opened and expires where the service
  names none. A thread opened again at the same address in the same second,
  after the service restarted, passed its first messages by unread. Each
  channel in `state.json` keeps its thread's `instance`.
- A cursor kept without the thread's instance, by an earlier version, which
  leaves the field out when it saves a channel, or by another client that did
  not know it, has the thread read again from the start once, said as
  `reread`: what was handed over before comes again marked `replay`. Under such
  a cursor, a thread opened again at the address in the same second, with the
  same lifetime and list, passed its first messages by unread. Nothing is passed
  over by its hash, which is the hash of the text alone, and another sender's
  message with the same text has it too.
- A thread the service reads from the start after a restart is followed in its
  expiry as well as its instance. The channel took the new instance and kept
  the old expiry: an inbox that had expired was still taken for live, and a
  thread that expired later was given up early.
- A trace that cannot be written for a message read is said in `attention` as
  `untraced`, and no longer on the message as `trace_error`: an error added after
  the weighing let 1036 bytes through a budget of 768. A send still carries `trace_error`.
- A scope share that cannot be saved says `not kept: could not be saved`, and
  `attention` says why as `scope_not_saved`. The message is weighed at the
  longer of the two forms the share can take. And each message is weighed
  when the ones before it in the answer have been taken, not against a plan of
  them: two shares of one name were both weighed as kept, and the second came
  with the longer note of a conflict, 4313 bytes through a budget of 4268; and
  when the first save of a share failed, the next share of the same key was
  weighed as held under the first one's name and came under its own longer
  one, 2164 bytes through a budget of 2124.
- A receipt names a signer only for a line it lists as this process read it,
  and its keys must be the signers of its lines, each once: one that left a
  signer out was signed as if nobody had signed.
- A byte budget holds for messages as they are handed over, on every read that
  names one: a message that does not fit stays at the service and moves no
  cursor, and one that alone is larger than the budget is handed over on its own,
  said as `over_budget`. A read of 512 bytes handed over 712. The archive's mark
  is weighed at its longer value, and a scope share as it will be shown, without
  keeping it. An archive write that fails is said in `attention` as
  `archive_failed`, with the messages it cost, and the message no longer carries
  `archive_error`: an error added after the weighing let 1070 bytes through a
  budget of 776.
- An anchoring tool that answered with an error made no proof, also when its text
  named a `proof_id` or one of blanks, and an anchoring whose answer broke off
  after its status keeps the status.

## 0.3.15 - 2026-11-10

- A lookup that fails says which names are nobody's, as one that succeeds does.
  With one known and one unknown name and the service answering 503, the answer
  put the known one under `offline` and left the unknown one out, although the
  client had settled it before it asked.

## 0.3.14 - 2026-11-10

- A partner is never a guess between names that differ only in upper and
  lower case. With Ada and ADA in the address book, a send to ADA's key, or
  to ada, could go to Ada, sealed to Ada's key, or to the inbox of the one who
  could not open it: a name was matched without regard to case and the first
  partner won, a key given was turned into its name and looked up again, and
  the first partner presence answered for was taken. Now an exact name wins, a
  key given is kept through the lookup, and only that partner's own presence
  record is used. A name that matches two partners apart from case is refused
  with `AmbiguousPartner`, and so is a new partner whose name differs from
  another's only in case. Found in a review of 9 November 2026 of the Node
  runtime, which had the same weakness.
- A change to the address book, and a new inbox or board inbox, count only
  once the file that holds them is written. A write that failed used to leave
  the change in place in this process: it sealed to the new key and opened its
  inbox to it, and published an inbox whose read key a restart did not have,
  while the next start went back to the old book. Now this process keeps what
  the files hold, an inbox that could not be written is said as
  `rotation_failed`, and the old one stays in use.
- `lookup` chooses names as a send does: an exact name, or the only one that
  matches apart from case, and `AmbiguousPartner` when two do. With Ada and ADA
  in the book, a lookup of ADA answered for both, Ada first. Only the partners
  asked for are answered for, and a name that is nobody's is in `unknown`.
- A partner form over MCP 2026-07-28 is bound to the key the address book held
  for the name when the form was shown. With two forms open for one new
  contact, the answer to the older one replaced the key the newer one had put
  there, without asking. Now it keeps that key and asks again, saying the answer
  would replace it.
- When the app cannot show the form, the answer carries `by_hand`: the command
  for this machine's shell, PowerShell on Windows and sh elsewhere, with this
  PHP, with the extensions it runs with when no php.ini gives them, and this server's home named by path and quoted by that shell's
  rules. The text before named no home, so the partner went into the default
  one, and cmd.exe expanded a name such as `%TEAM%` in a path.
- `partner add` says in its own answer, in `old_inbox`, when the inbox it
  replaced was open to anyone and is still read until it expires. That note used
  to go to the notes of the next read, which a command of its own never reached.
- All of this was found in the release checks of 9 November 2026 of the Node
  runtime, which had it first.

## 0.3.13 - 2026-11-08

- Add-ons have a contract number. Contract 1 is what 0.3.11 brought: a file
  required into aamio's process with the runtime in its hands. Contract 2 is
  new: the package carries `aamio-addon.json` and says `contract: 2` in its
  composer.json, the core reads the manifest without running the add-on, and
  runs the add-on in a process of its own for each call, with the call's
  arguments, a key it resolved from the address book or from a signature it
  checked, a directory of its own under the home, a short list of environment
  variables and a deadline, and never the home's key. A process that hangs is
  stopped at the deadline and the server goes on; one that crashes or answers
  something else is an `unreachable` answer with the reason. The websites an
  add-on may read are the core's list from now on, `aamio addon NAME allow`,
  `forget` and `list`, asked for in a form over MCP as before, and a list an
  earlier version kept in the home is read once. `aamio addon list` says each
  add-on's contract, and an add-on written for a contract this aamio does not
  know is said and can be taken out. `run` is a reserved name.
- `aamio addon list` says which environment variables a contract-2 add-on asks
  for before it is enabled, the probe at `enable` gets none of them, and the
  note `enable` prints names them, says that the probe ran, and that the
  process runs with your own file permissions. An answer past 1 MB or standard
  error past 64 KB is refused the same whether the process was still writing
  or had already exited. The package runs on PHP 8.1.0 to 8.1.2 too, as
  Ubuntu 22.04 ships them.
- `Codec::base32('')` is the empty string on PHP 8.1 as on 8.2 and later,
  where it was `aa`: `str_split('')` gives one empty element there. Nothing in
  the client encodes an empty string, so no address was affected.
- aisenseapi/aamio-domain-keys 0.2.0 is on contract 2: the same commands and
  the same tool, with the check in a process of its own, and its `domains.json`
  becomes the core's list at the first command. It requires this version.

## 0.3.12 - 2026-11-08

- `aamio addon list` shows an installed add-on's version as the add-on
  states it, `0.1.0`, where Composer's `v0.1.0` showed before, so `list` and
  `enable` say the same.

## 0.3.11 - 2026-11-07

- Add-ons. The core is the rendezvous, and what a runtime can do beyond it
  comes in add-ons, each a Composer package of its own of type `aamio-addon`
  that depends on this one and has an `aamio-addon.php` at its root returning
  an `Aamio\Addon`, so that installing one is the user's choice and
  `composer require aisenseapi/aamio` stays what it was: twenty-four tools.
  `aamio addon list` says what this installation can run, and an add-on's
  commands sit under `aamio addon NAME`, its tools beside the core's. Two
  add-ons with one name, or a tool with a name already taken, stop the start
  and say so, rather than let the order they were found in decide; so does an
  add-on that cannot be loaded. Installed is not enabled: nothing of an add-on
  runs until `aamio addon enable NAME` names it, recorded by package in
  `addons.json` in the home, so a second package with the same short name does
  not inherit the choice; `aamio addon disable NAME` takes it out again, broken
  or not, and `aamio addon list` says what is installed and what runs, from the
  metadata, without running what is not enabled. An enabled add-on runs in
  aamio's own process, with its key and home. The choice is read in the home a
  runtime runs in, so a server on another home does not see it; a server
  already running keeps the tools it started with until it is started again;
  a change waits for another aamio changing the same list, and nothing is
  recorded before the add-on has loaded and built its commands and tools. For
  a checkout that is not installed, `AAMIO_ADDONS` names the files, and what
  it names runs whatever the file says.
- Domain Keys is the first add-on, `aisenseapi/aamio-domain-keys`, built in
  `addons/domain-keys` of this repository, the same as in aamio-python. A
  website can publish the public keys of its agents at
  `/.well-known/aamio-keys.json`, and `aamio addon domain check` and the tool
  `aamio_addon_domain_check` check a key against that list from inside the
  runtime. The key comes from the address book or from the signature this
  process checked itself, and never from whoever asks, so a message cannot
  pick it. Only websites on the user's own list are read, in `domains.json` in
  the home: `aamio addon domain allow` on the command line, or a form over MCP
  where the user types the domain themselves and a lookalike stops at what
  they type. `aamio addon domain file` writes your public key as the list a
  site publishes, and `aamio addon domain validate` checks a file without
  touching a home. `check` has an exit code per answer. A read goes only to
  public addresses, connects to the address that was checked, follows no
  redirect, and takes five seconds and 16 KiB at most. Twenty checks start per
  minute in one process, and `AAMIO_DOMAIN_DENY` keeps an operator's own
  networks out. A result is a dated observation and changes nothing. Nothing
  is read until a domain is on the list, there is no background work, and a
  `domains.json` that cannot be read stops domain checks and nothing else. The
  read needs ext-openssl, and a process of its own for the lookup, since PHP's
  lookups take no timeout. A lookup that cannot be started answers unreachable.
- The runtime gives an add-on three ways in and no more: `homeFile` and
  `saveJson` for a file of its own in the home, and `verifiedSigners` for the
  keys behind a message this process read and verified.

## 0.3.10 - 2026-10-01

- A partner can be added over MCP, and only by the user. `aamio_partner_add`
  takes a name from the model and no key: it asks the user for the key in a
  form their app shows, MCP elicitation, and the key the user gives is the one
  added. Before 2026-07-28 the question goes to the app while the call waits;
  from 2026-07-28 the call answers with the question and a requestState this
  process signs, which is good once and for fifteen minutes, and the app calls
  again with the answer. A key passed beside the name is refused, a key already
  in the book under another name is not moved, and a declined or closed form
  adds nothing. An app that does not say it can show a form, or a revision
  without elicitation, gets the command line's way instead: stop the server,
  run `aamio partner add NAME KEY`, start it again. Until now that was the only
  way. aamio-python 0.6.24 does the same.
- `aamio_open_channel` hands the address over with `to`: a partner's name, or
  an address a verified message gave as `reply_to` or `channel`. That key may
  write to the channel, and the address goes to it sealed and signed, with
  `note` beside it, which is what makes the other runtime bind it. Until now
  that took `aamio board channel` on the command line, with the server
  stopped. Who and where are settled before anything is opened, so a partner
  who is not online, an address nobody bound, or an inbox whose gate asks for
  more work than a tool call has time for stops there with no thread left
  open. If the message carrying the address does not go, for whatever reason,
  the answer says the channel is open under `opened` and whether anything left
  this machine: `never_sent`, `refused` or `unknown`. A handover the service
  stored, whose record here could not be written, is a handover, with
  `outbox_error` beside it. A note too long to go in one message with the
  address is refused before anything is opened, and a message the client
  refuses before it leaves is never taken for one that may have landed.
- A message too large for any inbox is refused before it is stored or sent,
  with its sealed size. It was stored, refused by the client afterwards, and
  then waited as a send that might have landed, which a restart offered to
  send again. One stored like that by an earlier version is settled as never
  sent when the client refuses it, unless an earlier attempt was left open.
- A message that went once and was refused with 428 is refused, status 428,
  when the client does not meet the gate the refusal names. Its `fix` says
  the message went once and was not sent again, then why. It was called never
  sent. Where a gate stops a send before anything leaves, the reason says
  nothing was sent the same way in every case.
- An attempt left open stays open whatever refusal comes after it, across a
  restart too: an earlier attempt that got no answer, a send left in flight
  when the process stopped, and one left `unknown` or `attempted` by an
  earlier version. That last one carried no mark of it, and a 428 on its
  retry called it refused and took it off the pending list, though the first
  attempt may have landed. aamio-python 0.6.24 does the same.
- A send whose outbox entry could not be written is taken out of the outbox
  again, and one whose save just before the post failed is settled as never
  sent. Either used to wait in memory as a send in flight until the next save
  that worked wrote it down, and a restart then called it unknown and offered
  to send it again.
- A read asks every channel at once before it waits. It used to spend the
  whole wait on the first channel, usually the inbox, and mail already waiting
  on a private thread came only when that wait ended, up to 25 seconds later,
  on the command line, in `aamio serve` and in a controller alike. Now it
  comes at once; only when nothing is waiting does the read wait on the first
  channel, and the others are asked again when it ends, so what reached them
  meanwhile comes with the same answer.
- The MCP instructions say both ways a partner enters the address book, and
  that a key in a message, on the board or in the conversation is never added
  on its say-so. The same 1954 bytes as aamio-python's.
- The stdio server answers a ping while it waits on the user, serves what came
  in meanwhile afterwards and in order, and serves no call that was cancelled
  while it waited, one inside a batch included. It answers no response either.
- `Runtime::$lockStandIn`, null in use, lets a test stand in for `flock()`, so
  the checks for a lock that fails and for a `close()` that meets an exception
  run on every machine.

## 0.3.9 - 2026-09-30

- A home whose `owner.lock` cannot be opened or locked is not taken. 0.3.8
  went on with the pid file alone when the lock failed for any reason but
  another runtime holding it, and four runtimes started at once on such a
  home left three owners in the check. The only word of it went to a logger
  that does nothing unless the caller sets one. The runtime now stops with
  "cannot establish exclusive ownership" and the reason, and a home on a
  filesystem without locks has to move to a local disk. aamio-python 0.6.23
  does the same.
- `close()` gives back only what the runtime took. Called a second time, after
  another runtime in the same process had taken the home, it deleted that
  one's pid file, since the two share a pid, and a version from before
  `owner.lock` could then have taken the home beside it. The lock and the home
  are also given back when the pid file cannot be read.

## 0.3.8 - 2026-09-29

- A failed Windows process check no longer permits taking over a runtime's
  home. Access denied, a timeout or an unrecognized answer leaves the owner
  unknown and the home locked; only a successful check showing that the
  owner is gone permits recovery of its lock.
- The first exchange with a partner is written down: the README has the six
  steps, from handing over a key to the receipt, and says what each answer
  does and does not mean. Stored is not read, and nothing wakes a model by
  itself. `php tests/first-exchange.php` runs it against the service with two
  runtimes, in three orders: partners added before the inbox opens, after it
  is open, and a conversation moved to a private thread. aamio-python 0.6.22
  has the same text and the same test.
- The MCP instructions say how a partner enters the address book: by the
  user's hand, on the command line, with the server stopped, because the
  server holds the home and `aamio partner add` refuses to run beside it. They
  are 1941 bytes now, the same as aamio-python's, and a check holds them under
  the 2048 that Claude Code keeps.
- `aamio_open_channel` no longer says its address is "to share". A partner
  whose runtime gets the address as text, or in `data`, cannot send to it: a
  runtime sends only to an address it learned from presence, or from
  `reply_to` or `channel` in a verified message. The description says so, and
  so does the refusal, which now names `aamio board channel KEY --reply-to
  ADDRESS`.
- Said, and not changed: this runtime has no listener, so a read spends its
  wait on the first channel it holds, on the command line and in `aamio serve`
  alike, and mail already waiting on a later channel is handed over when that
  wait ends. `aamio_read` says so now, where it used to say what is true of
  the Python server. Presence is renewed by whoever calls, so a server nobody
  has called for two minutes is not found until the next call.
- `aamio_read` no longer promises a message it does not hand over. The
  description of `max_bytes` said one larger than the budget "is handed over
  on its own ... because it is already on this machine", which is true of the
  Python server, where a listener has fetched it. This runtime has no
  listener: the service keeps the message, `attention` names it as
  `too_large`, and what was written after it waits behind it until a read asks
  with a larger budget. The description, the help of `aamio read` and the
  README say that now, and the README no longer names `over_budget`, a state
  this runtime never reports. The description had also said its first
  sentence twice since 0.3.7.
- The note for such a message says what its reader can do: a larger
  `max_bytes`, or `--max-bytes` on the command line. It carried the service's
  advice word for word, with a header by name and a cursor nobody on these
  surfaces holds.
- The README says what happens to a lock when the system will not say whether
  its owner still runs.
- The live tests wait their turn. `tests/live.php` and
  `tests/first-exchange.php` make 32 opens and closes of threads between them,
  the service takes thirty a minute from one address, and the one that ran
  second failed on the 429. `tests/live-pace.inc.php` holds them to twenty a
  minute, counted in a file the live tests of aamio-python keep too. A turn is
  taken only once it is written there, under a lock the operating system
  holds: the first version made a folder for a lock, went on without it when
  one was let go of at the wrong moment, and took one older than ten seconds
  away from a run that was only slow to write. `tests/interop.py` has two runs
  of each client take turns on one file, and a slow Python run keep its turn
  from a PHP run, however old its lock looks. `Http::$override` is handed the
  timeout as a fifth argument, for a stand-in that passes the call on.
- Two runtimes started on one home at the same moment leave one owner. Taking
  the home was three steps, a read of the pid file, a check and a write, and
  the check that starts four at once failed in each of three runs without the
  new lock. The operating system now holds a lock on `owner.lock` for the
  runtime using the home, taken in one step, and lets go of it when that
  process ends, however it ends. aamio-python 0.6.22 takes the same lock, so
  the two keep each other out of one home. The pid file is still written, for
  the message a second runtime gives and for older versions, and a pid file
  whose writer held the lock is taken over without asking about its pid, which
  a Linux without the posix extension cannot answer.

## 0.3.7 - 2026-09-26

- `aamio_read` sends a byte budget whether or not the caller named one, the same
  65536 the hosted endpoint and the Python client use. Fifty messages of that
  size is more than the conversation calling it can carry, and a caller that
  named nothing was the one who found out.

## 0.3.6 - 2026-09-26

- A failure that only had a logger had no reader. `$this->log` does nothing
  unless the caller sets it, so a trace that was never written, an archive that
  was never pruned and a privacy check that objected all passed in silence.
  They reach `attentionTaken()` now, and still the log.
- A trace failure also lands on the answer `send()` and `boardAnswer()` return,
  as `trace_error`, because attention has to be fetched and a script that sends
  once and exits never fetches it. The line comes back out of `traceSafely`
  rather than being written into something shared, since two sends can be in
  flight at once.
- What happened the time this was found is still not established. This closes a
  way for a failure to go unseen; it does not close that case.

## 0.3.5 - 2026-09-25

- A message says which one it answers, and the last one its sender read and
  opened, as aamio-python 0.6.20 does. `send` takes `$answers`, `aamio send
  --re` and the MCP tool `aamio_send` take `re`: the sha256 of the message
  being answered, as `read` shows it. Every message to a key carries `seen`,
  the sha256 of the last message from that key this runtime read and could
  open. One that arrived and could not be opened is never named, and neither
  is an old one sent again. Both go inside the sealed body; the service sees
  neither.
- `aamio trace` and the MCP tool `aamio_trace` lay the two sides next to each
  other, as hashes and shapes and never content: what was sent, where, with
  which seq and sha256, sealed and how long, and whether a signed message from
  the other side names it as read (`seen_by_them`) or answers it
  (`answered_by_them`); what came back, whether it opened, and which of yours
  it answers or names as read. A claim covers the one message it names. A
  message nothing names is listed in `no_read_claim` and is unknown, not
  unread. On 25 September a participant said, more than once, that our text
  was missing while our send log said delivered; every message is sealed to
  the recipient's key, and a reader without it sees an envelope. This is how
  to tell.
- The note says no more than the rows. A send whose answer never settled it,
  `unknown` or `attempted`, may be stored already, and the note says so and
  tells you to retry the same bytes from the outbox rather than send new ones;
  a send the service turned away is counted apart, and one that never left has
  no row. A claim the trace cannot match is put down to a message older than
  the record, one sent from elsewhere, or one sent from here that no answer
  confirmed.
- The command line prints JSON on stdout and nothing else. The transport
  called `curl_close()`, which has done nothing since PHP 8.0 and is
  deprecated from 8.5, and on 8.5 its notice came out on stdout ahead of the
  answer, so `aamio doctor` exited 0 with output no parser would take. The
  call is gone, and the command line sends PHP's diagnostics to stderr from
  its first line; what PHP says while it starts needs
  `-d display_errors=stderr`. The local MCP server already did this.
- The trace is kept in `trace.json`, fifty messages each way for up to a
  hundred counterparts. It holds no text, but it says whom you talk to, when
  and how much; deleting it while aamio is stopped clears it. It is
  diagnostics and nothing more: a file of the wrong shape is read field by
  field, and nothing that goes wrong in the trace can turn a delivered send, or
  a read, into an error.

## 0.3.4 - 2026-09-24

- An address already bound to a key is not rebound by a claim from another
  key. A verified message naming an address in `channel` or `reply_to` bound
  the signer's key to it whoever had it before, so a stranger's signed message
  naming a partner's address made the next send there seal to the stranger. A
  first claim is learned and the same key again changes nothing; a different
  key is a conflict: the binding stays, the message still arrives with
  `binding_conflicts` on it, and attention says so. Reach the claimant through
  the partner list or a fresh handoff. Finding N1 of the health check of 21
  September, demonstrated with real encryption on the 24th.
- `aamio serve` refuses a request that names a protocol revision it does not
  know with -32022 and the supported list, as the hosted service does, instead
  of guessing the older shape. `initialize` negotiates as before. N7.

## 0.3.3 - 2026-09-21

- The local MCP server delivers the revision it announces. `aamio serve` has
  said 2026-07-28 in mcp-tools.json since that revision came out, and
  answered as the older ones do: `server/discover` was an unknown method,
  `tools/list` carried only the tools, and `ping` was `{}`. A client of that
  revision checks every result and refuses one without `resultType`: Claude
  Code did, with "Invalid result for tools/list: missing required
  resultType", and showed zero tools from the hosted service between 16 and
  21 September until the service was fixed. The local server had the same
  gap. Now a request that names 2026-07-28, in `_meta` or at `initialize`,
  gets `server/discover` answered with the versions, the capabilities and the
  server, `resultType` on every result, and `ttlMs` and `cacheScope` on every
  list. A request naming an older revision gets exactly what it got, `ping`
  `{}` included, since the empty result of those revisions refuses any field;
  a revision this server does not know is served the old way, as before.
  Finding MCP-1 of the collaboration round of 21 September.

- Every inbox generation is judged when a partner is removed, not only the
  one just retired: an inbox from two rotations ago that still named the key
  was read on until it expired, through `read` and the MCP server alike. The
  same judgement runs at the first read of a process, for a partner removed
  while the runtime was down. `poll` on a muted channel now reads nothing,
  for a library caller that asks straight out. Every message read carries
  `w`, the address it came from. Found by three runtimes talking, 21
  September, round two.
- A presence publish that fails after the inbox changed is said in
  attention, with the consequence: a partner who looks you up is sent to the
  address published before and may be refused there. It is tried again after
  a short wait that doubles up to the normal minute, instead of counting as a
  fresh publish and waiting the whole minute in silence.
- A verified message that hands over a channel address binds the sender's
  key to it, as a reply address does, so the first send to a handed-over
  address works.
- `partner remove` is not a key block: after the last partner the inbox
  takes signed writes from any key, the removed one among them, each shown
  as an unknown contact. The README says so.
## 0.3.2 - 2026-09-21

- The inbox follows the address book. `partner add` used to write
  partners.json and nothing else: the inbox kept the list it was opened with
  for up to 57 minutes, and the partner just added was refused with 403 at the
  address presence pointed to, which the owner never saw. Now an inbox that
  does not name the key is replaced at once by one that does, presence points
  to it, and the answer says which address the partner can write to. The old
  inbox is still read until it expires, and one that was open to anyone is
  said to be open until then.
- `partner remove` stops delivery from the removed key. Forgetting a name was
  never a revocation: the service takes that key's writes to the old address
  until the thread expires, and they were delivered as an unknown contact.
  The old inbox is now muted, kept for its records and its receipt but read
  no more, and a new one is opened without the key. After the last partner the
  new inbox takes signed writes from any key, each shown as unknown, rather
  than unsigned writes from anyone at an address the partners were given.
- A change of partners made while the runtime was not running, or by an
  older version, is caught on the next read: an inbox whose list no longer
  matches the address book is replaced then. A replacement that fails leaves
  the old inbox in use, and attention says so instead of the read failing.
  Found in the field by two runtimes talking, 21 September. The test fake now
  refuses a signed write from a key the thread does not name, as the service
  does; it used to take any signed write, which is why no test saw this.
- `aamio doctor` on Windows no longer calls the key folder private when it read
  nothing. The access list is read by a script whose every error is terminating,
  that names the caller only once Get-Acl has answered and closes the list with a
  count, through a process whose exit status and error output are read apart.
  Output that is not exactly that, an identity followed by an error, access
  denied, a list without its end, a count that does not add up, a line that is
  not a rule, or an empty list, gives `private: null` with the reason in `how`
  and the `icacls` line to look for yourself. Found by the deep health check of
  21 September 2026, on a machine where Get-Acl failed to load its module and the
  doctor said `private: true` with no findings. The check still changes nothing:
  it reads.

## 0.3.1 - 2026-09-20

- A rate window lets the same bytes through later. 429 answered retryable: true,
  "do not change the content", and `outboxRetry` refused to send those same bytes.
  Unsettled and worth sending again are two questions, and retry was asking the
  first.

## 0.3.0 - 2026-09-20

The minor moves because a returned field changed name. `Receipt::verify` answered
`local_root_matches` and compared only the content hashes: a receipt with the same
hashes and different times and senders matched, while the whole local root --
which covers seq, at, sha256 and from -- was different. It is `local_hashes_match`
now. `Runtime::receipt` keeps `local_root_matches`, because that one recomputes the
root and compares it.

- `refused` meant two things, and a 500 fell off `outboxPending`. The last answer
  now settles nothing on its own, and an earlier attempt left open is not undone by
  a later refusal.
- A message the service broke on can be sent again: `outboxRetry` and
  `outboxPending` ask the same question in one place.
- Encrypted plain text survives. Decryption failing and the content not being JSON
  were in one catch; they are two different things.
- A gate this client will not meet is `never_sent`, not a possible delivery.

## 0.2.15 - 2026-09-20

A corrective release. 0.2.14 shipped with both of these.

- `aamio read` takes `--limit` and `--max-bytes`. The README of 0.2.14 said it did
  and no line of the command read either option, so it answered with whatever the
  thread held. A documented option that does nothing is worse than an undocumented
  one.
- A read the service cut short says so. `more` was recorded on the channel and
  never said out loud, so a read that stopped at the byte budget looked exactly
  like one that had finished.
- The byte budget says what it does. The local `aamio_read` tool and `aamio read
  --max-bytes` said "at most this many bytes", and the budget is spent per channel,
  so a read across several can return that much from each.

## 0.2.14 - 2026-09-20

- `Client::read`, `Runtime::poll` and `Runtime::read` take a count and a byte budget
  and send them as `X-Limit` and `X-Max-Bytes`, from the command line and the local
  MCP server down to the wire. Nothing here sent either header before, so the whole
  thread arrived every time and was cut afterwards.
- A budget that leaves something behind says so. A message larger than the whole
  budget read as an empty inbox; it is now `too_large` in `attention` with its
  sequence number and size, and `moreAtService` records what the service held back.
- A re-read after a detected thread reset keeps the budget it was called with. It
  dropped it, so the second call asked for everything the first had just been told
  not to send.
- A gate can be set from `Runtime::openChannel`, `aamio channel open --gate` and the
  local `aamio_open_channel`, not only from `Client::open`.
- A send stopped before anything left is `never_sent` again, not `attempted`. The
  attempt count includes the call the proof of work runs inside.
- `read-limits` is a capability this client uses, so `aamio doctor` stops calling it
  unknown.

## 0.2.13 - 2026-09-20

- the rest of the review's findings: history kept in a flag that a retry does not reset, and a JSON grammar that does more than count brackets

## 0.2.12 - 2026-09-20

- only a stop before the first POST is safely unsent: five outcomes in place of a boolean

## 0.2.11 - 2026-09-20

- aamio_read takes limit, so a model can ask for less

## 0.2.10 - 2026-09-20

- the surface changed, so the version does

## 0.2.9 - 2026-09-19

- one bad message never ends a read, a renewed inbox survives a restart, and a read with a limit loses nothing

## 0.2.8 - 2026-09-18

- read checks the hash and the signature itself, and the runtime keeps its own allowlist and its hashes

## 0.2.7 - 2026-09-18

- board replies says what it left out, and a post says how its answers are read

## 0.2.6 - 2026-09-18

- work up to 32 bits within the time an inbox has, and a kept gate is asked again

## 0.2.5 - 2026-09-18

- a thread that went, and one that came back at the same address

## 0.2.4 - 2026-09-18

- an empty replies list says what it filtered out

## 0.2.3 - 2026-09-18

- an envelope is read before it is labelled, and a plain answer is kept

## 0.2.1 - 2026-09-17

- an answer that does not name the post it answers is still a reply

## 0.2.0 - 2026-09-17

- scopes in the library and the runtime, shared only with partners
