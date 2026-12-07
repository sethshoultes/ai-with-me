# The AI With Me note file

AI With Me can keep a person's notes as plain files: one Markdown file per note. Any tool can read and write them, and
a person can move between stores by moving files. Two words used below: a **feature** is one kind of note a plugin
keeps (Memory's notes are one feature), and a **home** is one AI With Me install, a WordPress site or one account on
ai-with-me.com.

## Which stores write these files

- **The GitHub store add-on for WordPress** (`ai-with-me-store-github`), in a private GitHub repo the person owns.
- **ai-with-me.com with a GitHub repo**, in the same repo layout. One home at a time: a repo another home claimed is refused (`.site`, below).
- **ai-with-me.com with a computer as the store**: the AI With Me connector on that computer keeps the files under
  `<its folder>/store/ai-with-me/`. While the computer is offline, ai-with-me.com holds new notes only as sealed queue
  items, never as files, and the computer writes them when it reconnects.

The WordPress site's own stores (its database tables, or private posts) do not write files. The WordPress add-on reads
and writes the format with `NoteFile` (PHP); ai-with-me.com and the connector use a port of it (`notefile.ts`).

## Where the files live

```
ai-with-me/
  .site                    the id of the home that uses this folder, then a newline
  README.md                what these files are, for a person who opens the folder
  <plugin basename>/<feature>/<id>.md
```

- **One note, one file:** `ai-with-me/<plugin basename>/<feature>/<id>.md`. Memory's notes are in
  `ai-with-me/ai-with-me-memory/ai-with-me-memory.php/memory/`.
- **The plugin basename** is the WordPress plugin's folder and main file, so it holds a `/`. Its characters are
  `A-Z a-z 0-9 . _ / -`, with no empty, `.` or `..` segment. A must-use plugin's basename starts `mu:`. The feature is
  `a-z 0-9 -`. Folder names keep their case.
- **On a computer,** whose disk may ignore case, the connector encodes each basename segment so two that differ only
  in case never share a folder: `_` becomes `__`, and an uppercase letter becomes `_` and the lowercase letter.
- **The file name** is the note's id plus `.md`.
- **`.site`** stops two homes sharing one folder. A home that finds another home's id there refuses to use it.
- **Other files:** a file whose name does not end in `.md` is left alone. A `.md` file anywhere else under
  `ai-with-me/` (other than `ai-with-me/README.md`) is not a note: the WordPress add-on reports it as unreadable
  (below), and ai-with-me.com and the connector, which read only each feature's own folder, ignore it.

## What is in a file

```
---
id: "3f2b8c1e-9a4d-4e6f-b1c2-5d7e8f9a0b1c"
owner: 1
topics: ["garden","tomatoes"]
source: "Claude"
level: "private"
created: "2026-12-06 09:30:00"
updated: "2026-12-06 09:30:00"
---
Plant the tomatoes after the last frost, around mid-May.
```

- **The frame:** the file starts with the line `---`, then the front matter, then the line `---` and its newline.
  Everything after that newline is the note's text, byte for byte. The text may be empty, but the closing `---` must
  still end with a newline: a file that stops at `---` is not read.
- **Bytes:** the whole file is UTF-8 with no byte-order mark, and lines end in `\n`. A file with Windows line endings
  (`\r\n`) or a byte-order mark is not read.
- **Each front matter line is `name: value`:** a name of `A-Z a-z 0-9 _` that does not start with a digit, a colon, a
  space, and one JSON value on that same line. No name appears twice. Writers put one space and compact JSON; readers
  also accept JSON's own spacing, such as `topics:  [ "a", "b" ]`.
- **Every file has four names:**

| name | value |
|---|---|
| `id` | the note's id: a lowercase UUID string, the same as the file name without `.md` |
| `owner` | the WordPress user id of the person the note belongs to, an integer from 1. ai-with-me.com writes 1. |
| `created` | when the note was first saved: a UTC string, `YYYY-MM-DD HH:MM:SS`, a real date and time |
| `updated` | when it was last saved, in the same form |

- **Every other name is one of the feature's own fields**, with the type the feature declares:

| type | value |
|---|---|
| `string` | a JSON string of at most 191 Unicode code points (an accent written as a combining mark counts as one more) |
| `int` | a JSON integer, written without a decimal point or exponent (`1.0` and `1e2` are not read) |
| `bool` | `true` or `false` |
| `list` | a JSON array of strings, each at most 191 code points |

- **Large integers:** keep `owner` and every `int` at most 9007199254740991 (2^53 − 1). The WordPress add-on reads
  integers up to 2^63 − 1, but ai-with-me.com and the connector refuse anything above 2^53 − 1, because JavaScript
  would read a different number.
- **A field may be left out.** The file itself checks only each field's type. Narrower rules belong to the feature:
  Memory's fields are `topics` (list), `about` (int, the user id the note is about), `shared` (bool), `source`
  (string, the app that saved it) and `level` (string), and Memory saves `level` only as `private` or `public`. A note
  with no level is private.
- **The order when writing:** `id`, `owner`, the feature's fields in the order the feature declares them, `created`,
  `updated`. A reader does not depend on the order.
- **How values are written:** as PHP's `json_encode` writes them with `JSON_UNESCAPED_UNICODE` and
  `JSON_UNESCAPED_SLASHES`. Letters outside ASCII and `/` are written as they are. Quotes, backslashes and control
  characters are escaped as JSON requires, and U+2028 and U+2029 are written as the escapes ` ` and ` `.
  The port writes the same bytes.
- **Text that is not valid UTF-8** is refused by every store before anything is written. `NoteFile::write` on its
  own does not check the note's text; its callers do.

## A file that is not read

A file that breaks any rule above is not read at all, never in part. That covers no front matter, a missing final
newline after `---`, `\r\n` line endings, a byte-order mark, a name that appears twice, a name the feature does not
declare, a value of the wrong type, and an id that is not its file name. The file
is left where it is, and the note is left out of every answer. Fix the file and the next read picks it up.

Where the stores differ:
- **The WordPress add-on** lists each such file on its owner's profile with the reason, and also lists a file larger
  than 1 MB and a symbolic link.
- **ai-with-me.com with a GitHub repo** never follows a symbolic link, skips a note whose text is over 8,000 code
  points, and answers a read with a storage fault, reading nothing, when any file in the feature's own folder is over
  1 MB. A large file elsewhere in the repo is skipped, not read.
- **The computer connector** never follows a symbolic link and skips a note whose text is over 8,000 code points.

## Editing by hand

You can open, edit, add and delete these files with any editor or tool. Keep each value on its one line, keep `id`
equal to the file name, keep `\n` line endings, and set `updated` when you change a note.
