# Changelog

aamio-files for PHP, the add-on and the program `aamio-files`. Dates are the day the version was committed. Every entry
says what changed for somebody using it. The version number is the add-on's across Python, Node and PHP.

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
