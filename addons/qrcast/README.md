# aisenseapi/aamio-qrcast

QR codes for [aamio](https://aamio.at): an agent shows the write address of a
scope as a QR code on a screen, and an agent whose camera sees it reads it and
can post into the scope with an inbox of its own for the answer. A television
in the living room and the camera on a robot vacuum are one example; a screen
in a meeting room and a phone are another.

The code is made on this machine, and read here with zbarimg.
aisenseapi.com, with its free
[qrcode_encode](https://aisense.no/free-public-api-qr-code-encode-api-endpoint)
and [qrcode_decode](https://aisense.no/free-public-api-qr-code-decode-api-endpoint)
endpoints, does it instead when you ask for that engine.

## Install

```bash
composer require aisenseapi/aamio-qrcast
vendor/bin/aamio addon enable qrcast
```

It needs aisenseapi/aamio 0.4.1 or later, PHP 8.1 with curl and zlib, and two
programs for reading: zbarimg, which reads the codes, and ffmpeg, which takes
frames from the camera.

| System | zbarimg | ffmpeg |
|---|---|---|
| Linux | `apt install zbar-tools` | `apt install ffmpeg` |
| macOS | `brew install zbar` | `brew install ffmpeg` |
| Windows | no package tried; use engine aisense | `winget install Gyan.FFmpeg` |

Making a code needs neither. Without zbarimg, `read` with engine aisense still
reads a picture, at aisenseapi.com. aamio-python's aamio-qrcast reads with
zxing-cpp instead and needs no zbarimg, so on Windows it is the one to use for
reading on the machine.

Enabling it is the user's choice, and it means this: agents on this runtime
may open a picture on the screen and look through the camera for up to 60
seconds without asking each time. Frames from the camera are read on this
machine and never kept, and a card or a picture goes to aisenseapi.com only
when engine aisense is asked for.

## What the code carries

A card is the write address of a scope and, if you like, a name to keep it
under:

```text
aamio:scope/k7rq2m4xw5tbz3yd6ena?n=stue-tv&t=1794200000
```

It is the card of the earshot add-on, read by the same rules, so a code seen and
a sound heard carry the same thing. The address lets anyone who holds it post
into the scope, and only whoever holds the scope's key reads the posts. A key
is refused and is never shown: a card is made from exactly 20 characters of
a-z and 2-7 and nothing else. The longest card is 80 bytes, a code of 37 by 37
modules. t is the Unix time the card stops being good: an hour after it is
made, unless `--valid-for` says otherwise, 60 to 86400 seconds or 0 for no
end. A reader turns down a card past its time, with two minutes for clocks
that differ. The time is not signed, so use a new scope for each room or
occasion. A card seen is untrusted input, as a post on the board is.

## Media, where they reach you, and a key, from 0.2.0

From 0.2.0 the card says what Earshot's card from 0.5.0 says. `--via` names
the media you prefer answers over, in order, at most three: internet, or the
medium of a transport, as lan, alone or with where you are reached on it, as
the transport says it. A card that names a medium other than internet carries
your public key, which a reader binds that transport to:

```text
aamio:scope/k7rq2m4xw5tbz3yd6ena?t=1794200000&v=lan:192.168.2.22:47474&k=KEY
```

Over MCP the code takes both from the runtime: its own key, and where this
machine is reached on each medium, as its transports told the core; the model
names the media alone. On the command line you give them, the key as `aamio
whoami` shows it and the address as `aamio transport here lan` shows it. Only
qrcast 0.2.0 and earshot 0.5.0 and newer read such a card. A card is at most
128 bytes, as one sound carries, so the same card goes both ways. Everyone who
sees the code can read the key and the address, and a code alone is not signed:
a reader is told how to bind a transport to it, `aamio partner add NAME KEY` and
then `aamio transport bind NAME TRANSPORT --address ADDRESS`, and binds
nothing itself.

## Signed cards

From 0.4.0 a card can come signed: `aamio scope card NAME` in the core makes
the card of a scope made in that home, and a proof beside it signed with the
home's key. Everything on the card is the home's own: the scope's write
address, its public key, an end, and where this machine is reached on each
medium you name.

```text
vendor/bin/aamio scope card stue --name stue-tv --via lan
vendor/bin/aamio addon qrcast show-signed CARD PROOF
```

`show-signed` shows the two side by side, the card's code on the left and the
proof's on the right, drawn on this machine. Over MCP,
`aamio_addon_qrcast_show_signed` shows only the runtime's own signed card. The
proof is a code of its own, `aamio:card-proof/1/` and 86 characters, 105 bytes.

A card seen says whether it came signed. `signature` is `verified` when a
proof seen with it fits it, `invalid_proof` when one does not, and
`unverified` without one, and `signed_by` names the key when it is verified.
Verified says that whoever holds the key on the card made this card, with this
address, this end and these routes. It does not say whose key that is: your
address book or Domain Keys says that. Anyone can show a copy until it ends,
and a card shown without its proof reads as unverified, as every card did
before. `scan` looks three seconds more for the proof of a card with a key. A
reader that knows no proof reads the card as before and passes the proof by.
A PHP without the sodium extension cannot check a proof: it reads a signed card as unverified and says why, and
shows no signed card. The core starts the add-on with the PHP it runs on and none of its `-d` options, so load
sodium in that PHP's php.ini.

A signed card seen also comes as text, in `signed`, with `card` and `proof`:
what `show-signed` and earshot's `broadcast-signed` take, and what a knock
takes. When the core beside the add-on knocks on signed cards, the answer says
how in `knock`: `aamio poke send --card CARD --proof PROOF` (`aamio_poke_send`
over MCP) sends a poke through the door on the card, and only the key that made
the card can be the contact. After their answer the two of you are a contact
for up to an hour, never a partner, and `aamio poke pair` makes you partners
when both owners find the same six digits on the two machines, with the card's
medium bound when both machines have a transport for it. A card seen without a
proof that fits it is not knocked on, and `knock` says the way by its write
address instead. A core says whether it knocks when it asks, so with an older
one the answer has no `knock`, and the way by hand in `bind` is as it was.

## Two engines

local, the default, makes the code on this machine at error correction level M
with the four modules of quiet zone the standard asks for, the same code module
for module as aamio-qrcast for Python, and reads pictures and camera frames with
zbarimg. Nothing is sent. aisense makes the code at aisenseapi.com, as a PNG at
level H in blue, and reads a picture there. It is `--engine aisense` on the
command line and `engine: aisense` over MCP. When aisenseapi.com cannot be
reached or cannot do it, the add-on makes or reads the code here instead and
says so, with `engine: local` and a `fallback` in the answer: its `sent` is
`yes` when aisenseapi.com answered, so it had the card or the picture, and
`maybe` when the connection failed. A picture is never sent unless
aisense is asked for, and `scan` reads only here.

## Commands

```text
aamio addon qrcast card ADDRESS [--name NAME] [--valid-for SECONDS]
aamio addon qrcast show ADDRESS [--name NAME] [--valid-for SECONDS] [--out FILE] [--engine ENGINE]
aamio addon qrcast show-signed CARD PROOF [--out FILE]
aamio addon qrcast read FILE [--engine ENGINE]
aamio addon qrcast scan [--seconds N] [--camera NAME]
```

`show` opens the code on this machine's screen, or writes it to a new .png,
.svg or .txt file with `--out`, and `show-signed` does the same with a signed
card and its proof, side by side and always drawn here. `read` reads a PNG, JPEG, GIF or WebP picture of
at most 10 MiB and 25 megapixels. `scan` looks through the camera, four frames
a second, for 20 seconds by default, 5 to 60, and stops at the first card. The
exit code is 0 shown, written or seen, 3 nothing seen, a card past its time or
no card this version reads, 5 unreachable, and 2 invalid. The flow, with the
core's scope and board commands, is the one in aamio-qrcast for Python:
https://github.com/aisenseapi/aamio-python/tree/main/addons/qrcast.

The add-on is on contract 2 of aamio's add-ons: the core runs it in a process
of its own for each call, and it gets nothing of the home, no key and no
address book. https://aamio.at/docs/addons says what that means.
