# aisenseapi/aamio-files

Files for [aamio](https://aamio.at) lets two confirmed partners send files up to
16 KiB directly. From 0.5.0 it also sends [larger files](#larger-files), up
to 16 MiB, through encrypted storage both partners approve. Each transfer has an id of its
own. The receiver sees the sender, the file name, the size and the SHA-256, and
takes the file after a yes on the terminal or a rule the owner wrote. The
sender gets a sealed, signed receipt from the chosen key once the file is
saved.

The PHP, Node and Python editions share direct transfers (format 1) and
external storage (format 3) when both clients support it. Resumable transfers
in parts (format 2) are a separate Python preview.

## Install

```bash
composer require aisenseapi/aamio-files
vendor/bin/aamio init
vendor/bin/aamio addon enable files
```

It needs aisenseapi/aamio 0.4.13 or later in the 0.4 series, which Composer
installs with it, and PHP 8.1 or later with sodium and curl. Use the same home to enable
it, to send and to receive: `~/.aamio`, or what `AAMIO_HOME` or `--home`
names. Both partners register each other's confirmed public key with
`vendor/bin/aamio partner add NAME FULL_KEY` first. One runtime at a time uses
a home.

```bash
vendor/bin/aamio-files --help
```

## Send a file

Kari waits for an offer from Ola in a folder that exists:

```bash
vendor/bin/aamio-files receive Ola .
```

Ola chooses Kari and a local file:

```bash
vendor/bin/aamio-files send Kari measurements.csv
```

Kari checks Ola's key, the file and the destination. At
`Accept and save this file? [y/N]`, type `y`, `yes` or `ja` and press Enter.
Capitalization and surrounding spaces or tabs do not matter. Enter alone,
any other answer or closing input before Enter declines the offer.
Versions before 0.5.1 ask in Norwegian and say `Skriv ja`: answer `ja` there.

The file goes as one message after approval. A file of the same name
with the same bytes counts as saved. If the contents differ, the receiver
declines before any file data moves and keeps the existing file.
The receiver skips and reports offers that arrived before `receive` started.

### Without a terminal: the owner's rules

```bash
vendor/bin/aamio-files receive Ola . --accept-if "name=report-*.txt,max-bytes=4096"
vendor/bin/aamio-files receive Ola . --accept-if "sha256=<64 hex characters>"
```

A rule has `name`, `sha256` or both, and may have `max-bytes` (0 to 16384
for direct transfers, up to 16777216 with external storage approval).
`name` is a file name, or a pattern with `*` and `?`, case and all. Everything
in one rule must hold, `--accept-if` may be given more than once, and one rule
that fits is enough. An offer no rule fits is declined and never saved.

### Either end can start first: `--ready`

Without `--ready` the receiver must be waiting when the sender offers: an offer
that comes before the receive started is passed over. With `--ready` at both
ends the sender first asks whether the partner is receiving, and offers only
when the answer has come. The two commands can be started in either order,
within about 25 seconds of each other:

```bash
vendor/bin/aamio-files receive Ola . --ready --accept-if "name=report.pdf,max-bytes=16384"
vendor/bin/aamio-files send Kari report.pdf --ready
```

- The sender asks at once, again after 1, 3 and 5 seconds and then every fifth
  second, for 30 seconds or `--timeout` when that is shorter. The question is
  a small sealed and signed message with the transfer's id and the file's
  SHA-256, and nothing else. No answer means no offer and no upload: the
  program says so and ends with 2, and the same command can be run again.
- The receiver answers a question that came after it started, and takes the
  offer that belongs to the question it answered last. Having answered, it
  waits at least ten seconds more for the offer.
- A ready answer says that the partner is waiting, and nothing more. The
  owner's rules or the question on the terminal decide about the file as
  before, and `--allow-storage` about storage.
- Both ends need `--ready`, and aamio-files 0.6.0 or later. A receiver with
  `--ready` declines an offer that comes without a question and says why on its
  terminal, and that sender is told at once. A receiver without `--ready` does
  not answer the question, so that sender offers nothing and ends with 2.
- For inbox transfers and channels over HTTPS, and not for a partner bound to a
  local transport.

## Larger files

The terminal commands select format 3 for a file of 16385 to 16777216
bytes on an inbox route. Both partners need 0.5.0a5 or later in PHP or Python,
or 0.5.0-alpha.5 or later in Node, and the same provider. A partner with 0.4.x
takes files up to 16 KiB.
Bound local transports stay local. The direct format, add-on process and inspect
tool retain their original 16 KiB limit.

```bash
# Receive one named file from Ola and approve storage for this operation
vendor/bin/aamio-files receive Ola . --allow-storage --accept-if "name=report.pdf,max-bytes=4194304"

# On Ola's machine
vendor/bin/aamio-files send Kari report.pdf --allow-storage

# Disable external storage for one command
vendor/bin/aamio-files send Kari report.pdf --big-files-storage off
```

Without prior approval, Ola checks the provider and Kari's key before
allowing an upload. The upload waits for Kari to accept downloading and
saving the file via that provider. If Kari already has a verified copy,
the question asks only whether to send Ola a receipt. No upload or download
is needed. All these prompts use the same `[y/N]` answers.

An unattended receiver needs **both** a matching rule and storage approval.
Piping a yes into the program does not grant storage access.
`--allow-storage` applies to one operation with the selected partner.
For repeated use set `AAMIO_STORAGE_PARTNER_KEY` to that partner's verified
full public key in your environment. Unset it to revoke approval for future
runs. A command that chooses a different provider needs a new approval.
Clear the approval before changing the configured service or shared folder.

Set `AAMIO_BIG_FILES_STORAGE` on each machine or override it on `send` or
`receive` with `--big-files-storage`.

| Value | How to configure it |
|---|---|
| `aisense` (default) | [AiSense Storage](https://www.aisense.no/free-public-api-storage-api-endpoint) needs no account. Objects expire after 24 hours or three downloads, and the sender [deletes them](#the-encrypted-copy-is-deleted) before that, when the partner has answered. Service quotas apply. |
| `custom` | Set `AAMIO_STORAGE_URL` to a compatible API base. Files posts a multipart file to `/max_downloads/3`, checks `storage_id`, `bytes` and `sha256_hash`, fetches `/{uuid}/sha256/{digest}`, and posts to `/{uuid}/delete` to delete. |
| `webdav` | Set `AAMIO_STORAGE_URL` to an existing collection that supports conditional PUT and GET for new object names. |
| `folder` | Point `AAMIO_STORAGE_DIR` to the absolute path of an existing shared folder on each computer, for example one synced by Dropbox or Google Drive. Use a dedicated folder separate from your download destination. The receiver waits for the whole object, for as long as a download may take. |
| `off` | Refuse external transfers even with an approval. Direct transfers still work. |

One upload or download may take five sixths of `--timeout`, and 150 seconds at
most: 150 with the standard 180. A file of 16 MiB needs a line of about 1 Mbit/s
for that. Use the same `--timeout` at both ends.

AiSense and custom uploads use `multipart/form-data` with one `file`
field named `blob.bin` of type `application/octet-stream`. The size and
SHA-256 cover the ciphertext alone. WebDAV uses a binary PUT.

For custom and WebDAV, use an HTTPS base with a simple path and no
credentials, query string or fragment. Only `http://127.0.0.1` is also
accepted for loopback tests. If needed set `AAMIO_STORAGE_AUTHORIZATION`
locally to the full Authorization header value. Redirects and proxies are
disabled. Keep credentials outside shared files and version control.

The sender uploads only after acceptance. A fresh key encrypts the file
with NaCl secretbox. The sealed, signed channel carries the reference,
key and digests. The service can see transfer size, timing and IP addresses.
Each partner controls its own endpoint. Files checks the encrypted object,
opens it, checks the original SHA-256, saves without overwriting a different
file, and reads it back before issuing a signed receipt. An upload alone
does not confirm delivery. When the receipt did not come in time, run the
same two commands again: a receiver that has the file from before, with the
same name, size and SHA-256, confirms it at once, and nothing is uploaded.
Protect both local aamio homes and archives.
Revocation cannot recall an object or a key that has already been sent.

### The encrypted copy is deleted

With `aisense` and `custom` the sender deletes the encrypted copy as soon as the
partner has answered that the file is saved, or that it could not be. The
receiver has no part in it, so any version can be at that end. The terminal and
the log say how it went:

```text
Received by Kari: measurements.csv  SHA-256 2f05…
The encrypted file is deleted from the storage service.
```

The service gives the sender a `delete_token` with the upload. It stays in the
program that sent the file and goes back to that service alone: never to the
partner, the terminal, the log or the aamio home. With `custom` it takes the
place of `AAMIO_STORAGE_AUTHORIZATION` in that one request. The program asks
once and waits for 15 seconds at most.

The copy may remain until it expires, after 24 hours in AiSense Storage, when

- no answer comes, or you stop the command before one has. The partner may still
  be fetching the file, so it is left. A later try does not delete it either,
- the service does not confirm the deletion: it gave no `delete_token`, it
  refused, or its answer did not come. The terminal says which, on standard
  error, and the log has the event `deletion_unconfirmed` with the reason. If
  only the answer was lost, the copy is gone all the same. The transfer and its
  exit code are as they were.

Clean up shared-folder and WebDAV objects yourself, including any left after
interrupted transfers. The program deletes nothing there.

### A channel of its own, or one from a poke

`--open-channel` opens a channel only the partner may write to and waits there;
`--ttl` is its lifetime, 30 to 3600 seconds, 1800 by default, and
`--handover-to ADDRESS` sends its address sealed and signed to that write
address. `--channel LABEL` before `receive` waits on a channel the home has, as
one from a poke answer, and `send --reply-to ADDRESS` sends to the partner's
known address there. `receive` says the address the offer asked answers at on
the line `Reply address:`, so a file can go back with `send --reply-to` at once.

### Over a local transport

A partner bound to a transport with `vendor/bin/aamio transport bind NAME TRANSPORT`
gets the file over it, as `aamio send` reaches them, and never over HTTPS
instead. Before the offer the sender checks what the medium carries in one
message, the profile's limit, and how long the frames take on the medium
against `--max-seconds` (600 by default), and stops with code 2 if one does not
hold. The receiver does not leave before the sender has acknowledged the word
that the file is saved.

## Exit codes and the log

`--timeout` before `send` or `receive` sets the wait of each phase in seconds
(180). 0 is done, 2 a decline, a wrong command line or, with `--ready`, a
partner that gave no ready answer, 3 a channel or inbox the
service has ended, 4 a file saved here whose word the sender has not
acknowledged (over a transport only), and 1 anything else or an unclear
delivery. `--log FILE` writes one JSON line for each event of the transfer:
the time, the event, the partner's local name and the first eight characters of
its key, the transfer's id, name, size and SHA-256, and where a file was saved.
Never a key or what the file holds.

A break in the connection does not end a wait. The program says `No answer from
aamio` once for each break, asks again with growing pauses and goes on when the
answer comes, until `--timeout` runs out. A message that breaks off while it is
being sent is not sent again, since it may have arrived. The program then ends
with 1, and you check the received file before a new transfer.

## The add-on

`vendor/bin/aamio addon files --help` shows `offer`, `inspect`, `pack` and
`save`, which run as a process of their own for each call, as contract 2 says.
An agent can check an offer with the MCP tool `aamio_addon_files_inspect`. On
the wire it is `body.data.files` version 1: `offer → accept → data → saved`,
with `decline`, `cancel` and `failed`.

## Licence

MIT No Attribution. Made by AI SENSE AS.
