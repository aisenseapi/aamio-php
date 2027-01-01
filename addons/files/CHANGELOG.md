# Changelog

aamio-files for PHP, the add-on and the program `aamio-files`. Dates are the day the version was committed. Every entry
says what changed for somebody using it. The version number is the add-on's across Python, Node and PHP.

## 0.6.0 - 2027-01-01

The same number as the Python and Node editions' 0.6.0.

- `--ready` on `send` and `receive`: either end can start first. The sender asks whether the partner is receiving before
  it offers anything: at once, again after 1, 3 and 5 seconds and then every fifth second, for 30 seconds or `--timeout`
  when that is shorter. The receiver answers a question that came after it started. Up to 0.5.2 an offer that came
  before the receive started was passed over, and the sender waited out its time.
- No ready answer means no offer and no upload. The program says who did not answer and within how many seconds, and
  ends with 2. The same command can be run again.
- The question and the answer are two new small frames, `ready_request` and `ready`, sealed and signed like the others.
  They carry the format, the transfer's id and the file's SHA-256, and no name, content or storage reference. A ready
  answer is no consent: the owner's rules, the question on the terminal and `--allow-storage` decide as before.
- Both ends need `--ready`. A receiver with `--ready` declines an offer that comes without a question and says why, and
  that sender is told at once. A receiver without it, or with 0.5.2 and older, does not answer the question, so that
  sender offers nothing.
- A receiver that has answered waits at least ten seconds more for the offer. A sender that starts again is answered in
  place of the one that went away. An inbox that is renewed during the wait is heard as the old one was.
- In the handshake the service has five seconds for each request, and a question or an answer it gave no answer to is
  made again at the next turn. One request that never came through would otherwise hold the sender past its 30 seconds,
  with the other questions unasked.
- Without `--ready` everything is as in 0.5.2, and files go to and come from 0.5.2 and older as before. `--ready` is for
  inbox transfers and channels over HTTPS, and not for a partner bound to a local transport.
- `Transfer::sendFile` and `Transfer::receiveFile` take a last argument `bool $ready`. A send that got no ready answer
  throws `NotReady`, which is a `Refused`.

## 0.5.2 - 2026-12-24

The same number as the Python and Node editions' 0.5.2.

- The encrypted copy of a file over 16 KiB no longer stays in AiSense Storage for a day. The sender deletes it when the
  partner has answered that the file is saved, or that it could not be, and the terminal says so. The same goes for a
  `custom` service that gives a `delete_token` with the upload.
- When no answer comes the copy is left until it expires, since the partner may still be fetching it.
- The token that deletes the copy stays in the program that sent the file. It is never sent to the partner, shown, logged
  or saved.
- A deletion that is not confirmed changes neither the transfer nor its exit code. The terminal says why, and that the
  copy may remain until it expires. The log has two new events, `object_deleted`, and `deletion_unconfirmed` with the
  reason.
- WebDAV and a shared folder are yours to clean up, as before.
- Files go to and come from 0.5.1 and older as before. The sender does the deleting, so it is the sending end that needs
  this version.

## 0.5.1 - 2026-12-23

The same number as the Python and Node editions' 0.5.1.

- The program speaks English. Its questions, messages and help were Norwegian up to 0.5.0. The exit codes, the events in
  `--log` and what goes on the wire are the same, so a script that reads those needs no change. One that waits for words
  on the terminal does, and so does one that reads the words in the log's `rule` and `detail`.
- The questions end with `[y/N]`. Type `y`, `yes` or `ja` and press Enter to approve. Empty lines, other answers and
  unfinished input decline. The prompts distinguish saving a file, allowing an upload, downloading from the selected
  provider and sending a receipt for a verified copy. Storage permissions and automatic acceptance rules are unchanged.
- An answer needs its Enter. 0.5.0 also took a `ja` from input that ended right after the word, as `printf ja` gives
  through a pipe. That is a no now, and `echo ja` is still a yes to an ordinary offer.
- A yes piped from Windows PowerShell 5.1 counts. In a window that is UTF-8 it puts an invisible byte order mark before
  what it pipes, and that made the answer a no.
- A break in the connection no longer ends a transfer that is waiting. When the connection fails, or something on the way
  answers with HTTP 5xx, the program says so once, asks again with growing pauses and goes on when the answer comes, until
  `--timeout` runs out. Up to 0.5.0 one such answer stopped the wait at either end, also when the file was already saved.
- The format-1 vectors give the reasons of the accept rules in English. Check a copy against the vectors of its own
  version.
- Files go to and come from 0.5.0 and 0.4.6 as before.

## 0.5.0 - 2026-12-21

The first stable release since 0.4.6, the same number as the Python and Node editions' 0.5.0.

- A file over 16 KiB and up to 16 MiB goes through storage both partners approve (format 3). A partner with 0.4.x
  takes files up to 16 KiB as before.
- The same file sent again is confirmed at once by a partner that has it, and a name another file has in the receiver's
  folder is declined before anything is sent.
- Format 2, which resumes a transfer over a local transport, is in the Python edition only.
- `composer require aisenseapi/aamio-files` gives this release. Nothing changes since 0.5.0a6.

## 0.5.0a6 - alpha, 2026-12-20

- An offer is declined at once when another file in the folder has its name, and the terminal says why. Before this the
  whole content was sent first, up to 16 MiB through the storage or minutes over a radio, and refused as it was saved.
  Both programs end with 2 now, as for any other no, where they ended with 1. Nothing is overwritten, as before.
- The same pre-release as the Python edition's 0.5.0a6 and the Node edition's 0.5.0-alpha.6.

## 0.5.0a5 - alpha, 2026-12-20

- A file over 16 KiB and up to 16 MiB can go to a partner through storage both of you approve (format 3). It is
  encrypted on your computer, and the key goes sealed to the partner. Choose AiSense Storage (the default), a
  compatible API, WebDAV, a shared folder or `off`.
- Did the word that the file was saved not come? Send the same file again. A partner that has it answers at once, and
  nothing is uploaded.
- The same pre-release as the Python edition's 0.5.0a5 and the Node edition's 0.5.0-alpha.5. Format 2, for resuming over
  a local transport, is in the Python edition only.
- Format 1 is unchanged. `composer require aisenseapi/aamio-files` still gives 0.4.6.

## 0.4.6 - 2026-12-17

- The same number as the Python and Node editions' 0.4.6. Nothing changes in the PHP edition: it already writes UTF-8,
  which the Python edition now does on a pipe on Windows as well, and its Composer package already holds the format-1
  vectors, `tests/format1.json`, now as the Python edition 0.4.6 writes them.

## 0.4.5 - 2026-12-17

- The first PHP edition, the same as aamio-files 0.4.5 for Python and Node: the same format 1 for files of up to 16 KiB,
  the same checks and reasons in the add-on, and the same program on the terminal, with the same words and exit codes.
  A sender of one edition and a receiver of another make one transfer, over inboxes at aamio.at and over a transport
  bound to the partner, such as aamio-lan. Install with `composer require aisenseapi/aamio-files`, enable with
  `vendor/bin/aamio addon enable files`, and run `vendor/bin/aamio-files`. It needs aisenseapi/aamio 0.4.13 or later in
  the 0.4 series.
