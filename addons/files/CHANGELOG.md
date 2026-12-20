# Changelog

aamio-files for PHP, the add-on and the program `aamio-files`. Dates are the day the version was committed. Every entry
says what changed for somebody using it. The version number is the add-on's across Python, Node and PHP.

## Unreleased

- Files above 16 KiB and up to 16 MiB can use encrypted storage with approval from both partners.
  Choose AiSense (default), a compatible API, WebDAV, a shared folder or `off`.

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
