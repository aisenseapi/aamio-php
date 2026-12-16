# Changelog

aisenseapi/aamio-earshot, the add-on, called aisenseapi/aamio-sound up to 0.2.0. Dates are the day the version was
committed; it is tagged on release, and the two are the same day. Every entry
says what changed for somebody using it.

## 0.9.1 - 2026-12-16

- Nothing changes in this edition: the number follows Earshot 0.9.1 in Python,
  where earshot-link now gives `pw-play` raw PCM. Here `pw-play` plays a WAV
  file with its header, as before.

## 0.9.0 - 2026-12-15

- The manifest is the same as the Python edition's, which in 0.9.0 has the method hop: a card and its proof in
  tones that hop between three sets, so the echo of a room does not stop them. This edition refuses hop by name, with
  `method_python_only`, as it refuses chirp, afsk and ook, before anything plays, records or is sent. The refusals
  no longer name a version.

## 0.8.0 - 2026-12-15

- Listening as the sound arrives, `listen --engine live` (`engine: live` over MCP), is in the Python edition of 0.8.0.
  The manifest is the same in every edition, so this one hears the word too: it refuses it with `live_python_only`,
  says where live listening is, and never opens the microphone for it. So are the methods chirp, afsk and ook of
  `--method` (`method` over MCP) on `broadcast`, `broadcast-signed`, `listen` and `decode`: this edition refuses them
  with `method_python_only` before anything plays, records or is sent, and `fsk`, the default, works as before.
  Everything else is as in 0.7.0.

## 0.7.0 - 2026-12-14

- **Knocking on a signed card:** a signed card heard gives the card and its proof as text, in `signed`, and says in
  `knock` how whoever made it is knocked on: `aamio poke send --card CARD --proof PROOF` (`aamio_poke_send` with
  `card` and `proof` over MCP), after which `aamio poke pair` can make the two partners. A card that came without a
  signature that fits it says the way by its write address instead. `knock` is said only to a core that has those
  commands, which the core says of itself when it asks, so with an older core the answer is as it was. The way by
  hand, `aamio partner add` and `aamio transport bind`, is still said in `bind`. The same in all three runtimes.

## 0.6.0 - 2026-11-30

- **Signed cards:** `broadcast-signed CARD PROOF` (`aamio_addon_earshot_broadcast_signed` over MCP) plays a card from
  `aamio scope card`, then its proof in the band above the card's, made on this machine: about 30 seconds in all.
  A listener that takes the first band with a packet in it hears the card in its band as before. A card heard says
  whether it came signed, as qrcast's does: the band above the card's is read on this machine for the proof,
  whichever engine heard the card. Many speakers and microphones lose the band above, and the card is then heard as
  unverified. A card in ultrasound has no band above it and is not played signed. Over MCP only the runtime's own
  signed card is played. Needs the sodium extension to check a proof: without it a signed card is heard as
  unverified, with the reason, and none is played.
- **`listen` records 40 seconds by default, up from 30:** a signed card and its proof take about 30 seconds, so a
  listener that started more than a few seconds before them heard the card alone. `--seconds` (`seconds` over MCP)
  still takes 5 to 40.

## 0.5.1 - 2026-11-27

- The examples, the help and the manifest name the documentation address `00:00:5E:00:53:01` for Bluetooth
  instead of a real adapter's. Nothing else changed; the number is the same in all three runtimes.

## 0.5.0 - 2026-11-19

- A card can name the media the one who plays it prefers answers over, with
  `--via` (`via` over MCP), in order and at most three: internet, or the
  medium of a transport, as lan, or bt in aamio-python. A card that names a
  medium other than internet carries their public key, from `--key` on the
  command line and the runtime's own over MCP, so a listener can bind that
  transport to it. Only earshot 0.5.0 and newer reads such a card; without
  `--via` and `--key` the card is the one earlier versions made, byte for byte.
- A medium on a card can carry where the one who plays it is reached on it,
  as their transport says it: `lan:192.168.2.22:47474`. Over MCP the card
  takes it from the runtime's own transports, and the model names the media
  alone; on the command line `aamio transport here` shows it. Nothing here
  knows a medium, so a transport made later is carried the same way. Needs
  aisenseapi/aamio 0.4.1.
- A card heard with media and a key says how to bind a transport to it, with
  `aamio partner add` and `aamio transport bind`, with `--address` when the
  card says where, and binds nothing itself. A key with the shape of a scope's
  key or a read key is refused, as an address of that shape always was.
- Over MCP the listener names the transport to bind: the first medium on the
  card that one of this machine's transports carries, under that transport's
  name, so nobody has to know which transport carries which medium. When none
  does, it says so. On the command line TRANSPORT stands for it, as before.
- Over MCP a medium whose transport on this machine gives no address, as
  sound, goes on the card alone, and the note says why rather than what to
  put right.

## 0.4.0 - 2026-11-17

- The number follows aamio-earshot in Python, which now carries earshot-link,
  a transport over sound. Nothing changed in this runtime.

## 0.3.4 - 2026-11-14

- Every program starts by its full path, from the folders `PATH` names by a
  full path and never from the working directory, however `PATH` names it:
  PowerShell from the folder Windows keeps it in, a recorder or a player, and
  on Windows only an `.exe`. A lookup that found the installed program was
  followed by a start by the bare name, which Windows looks for in the working
  directory first, so a `sox.exe` there ran in place of the installed one.

## 0.3.3 - 2026-11-12

- An unknown call is said as the editions for Python and Node say it: a name
  as it is, and anything else as JSON. The kind and the name were in quotes.
- The number is the add-on's, the same for
  aamio-python, aamio-php and Node: in the edition for aamio-python, a card
  whose time is far ahead stopped the listener on Windows, and 0.3.3 puts that
  right there. This edition heard such a card already.

## 0.3.2 - 2026-11-09

- When aisenseapi.com answers but cannot do the work, with a 503 or a 429, or
  cannot be reached, the sound is made or read is done on this machine as before, and the
  answer now says that the card or recording had gone to aisenseapi.com with the request,
  or may have. 0.3.1 said nothing went to it, also when aisenseapi.com had
  the whole card or recording before it answered 503. `fallback.sent` is `yes` when
  aisenseapi.com answered and `maybe` when the connection failed.
- `broadcast --out` writes the whole WAV or nothing. 0.3.1 did not check what
  fwrite took, and could answer `written` for a WAV the disk had cut short; a
  second try was then refused, as the file was there. Now a file that could not
  be written to the end is removed again, and the answer is `out_not_written`.
- A card heard by `listen` is judged by the clock when the recording ended, not
  when listening began, so a card that runs out while the microphone is open is
  turned down.
- A WAV with the WAVE_FORMAT_EXTENSIBLE header over 16-bit PCM, as many
  recorders write it, is read. It goes to aisenseapi.com with the same samples
  under the plain PCM header, the one aisense reads.
- An answer is written with U+FFFD for bytes that are not UTF-8, and one that
  cannot be written as JSON at all says so, rather than leave the core with
  nothing to show.

## 0.3.1 - 2026-11-09

- The README says how to enable the add-on under its new name, `vendor/bin/aamio addon enable earshot`.
  0.3.0 still said enable sound, which is no longer there, and opened with the
  old name.

## 0.3.0 - 2026-11-09

- aamio-sound is now aamio-earshot: the package, the command `aamio addon
  earshot` and the MCP tools aamio_addon_earshot_broadcast,
  aamio_addon_earshot_listen and aamio_addon_earshot_decode. Install it with
  `composer require aisenseapi/aamio-earshot` and enable it with `aamio addon enable earshot`.
  The card, the sound and the two engines are those of 0.2.0.

## 0.2.0 - 2026-11-08

- Two engines. `--engine local` (engine over MCP) makes and reads the sound on
  this machine, with aisense's own implementation of aisense-audio-v2, as a class of the add-on: the same sound byte for byte, read the same way, and
  neither the card nor the recording leaves the machine. aisense stays the
  default. When aisenseapi.com cannot be reached, the work is done here instead,
  and the answer says so with engine local and a fallback. Every answer says
  which engine did the work.

## 0.1.1 - 2026-11-08

- A card says until when it is good, t= in Unix seconds: an hour after it is
  made, unless `--valid-for` (valid_for over MCP) says otherwise, 60 to 86400
  seconds or 0 for no end. A listener turns down a card past its time as
  `expired`, exit code 3, with two minutes for clocks that differ, so a
  recording played again later is not taken for a fresh card. The time is not
  signed: a new scope for each occasion is still what stops someone who
  re-encodes the sound. 0.1.0 does not read a card with t, and says so.
- On Windows, the answer when nothing records says how to get SoX: winget
  install ChrisBagwell.SoX.

## 0.1.0 - 2026-11-08

- The first version. `aamio addon sound card`, `broadcast`, `listen` and
  `decode`, and the MCP tools aamio_addon_sound_broadcast,
  aamio_addon_sound_listen and aamio_addon_sound_decode. A card carries the
  write address of a scope, exactly 20 characters, and never a key. The sound
  is made and read by aisenseapi.com, and played and recorded by a program on
  the machine. On contract 2 of aamio's add-ons, and it needs
  aisenseapi/aamio 0.3.13 or later.
