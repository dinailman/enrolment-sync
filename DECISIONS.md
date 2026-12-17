# Decisions

Where the brief is unclear or silent, or its rules pull in different directions, this file records what I chose and why.

## Contents

Places where the brief's rules pull in different directions: [D1](#d1-stored-enrolments-that-are-not-in-the-file) and [D16](#d16-a-header-but-no-data-rows) (the database must match the file, but a file can be broken or empty), and [D3](#d3-a-later-duplicate-that-is-newer-than-the-first-from-the-brief) (the first row wins, but older data must not replace newer data).

**Reading the file**

- [D12](#d12-what-line-means) What "line" means
- [D26](#d26-extra-columns-and-how-columns-are-found) Extra columns, and how columns are found
- [D19](#d19-a-column-that-appears-twice-in-the-header) A column that appears twice in the header
- [D15](#d15-reason-code-for-a-row-that-cant-be-read) Reason code for a row that can't be read
- [D17](#d17-a-quote-that-is-never-closed) A quote that is never closed
- [D18](#d18-text-that-isnt-utf-8) Text that isn't UTF-8
- [D16](#d16-a-header-but-no-data-rows) A header but no data rows

**Checking and normalising values**

- [D14](#d14-which-fields-are-required) Which fields are required
- [D13](#d13-a-row-with-several-problems) A row with several problems
- [D11](#d11-missing-first-or-last-name) Missing first or last name
- [D6](#d6-unknown-role-or-status) Unknown role or status
- [D21](#d21-upper-and-lower-case-in-role-and-status) Upper and lower case in role and status
- [D23](#d23-email-addresses) Email addresses
- [D9](#d9-name-normalisation) Name normalisation
- [D22](#d22-course-codes) Course codes
- [D33](#d33-very-long-course-codes) Very long course codes
- [D20](#d20-accepted-date-formats) Accepted date formats
- [D7](#d7-offsets-skipped-hours-and-repeated-hours) Offsets, skipped hours and repeated hours
- [D8](#d8-an-enrolment-that-ends-when-it-starts) An enrolment that ends when it starts

**Comparing rows within a file**

- [D4](#d4-order-of-the-checks-within-a-file-from-the-brief) Order of the checks within a file
- [D3](#d3-a-later-duplicate-that-is-newer-than-the-first-from-the-brief) A later duplicate that is newer than the first

**Comparing with the database**

- [D5](#d5-reason-code-for-update-and-unchanged) Reason code for update and unchanged
- [D2](#d2-a-row-that-is-older-than-the-stored-enrolment) A row that is older than the stored enrolment
- [D25](#d25-only-source_updated_at-is-newer) Only `source_updated_at` is newer
- [D10](#d10-different-names-for-the-same-person) Different names for the same person
- [D1](#d1-stored-enrolments-that-are-not-in-the-file) Stored enrolments that are not in the file

**Previews, imports and output**

- [D27](#d27-what-an-empty-database-is) What an empty database is
- [D28](#d28-a-newline-after-the-json-output) A newline after the JSON output
- [D29](#d29-two-imports-at-the-same-time) Two imports at the same time
- [D30](#d30-where-the-api-keeps-a-preview) Where the API keeps a preview
- [D31](#d31-applying-a-preview) Applying a preview
- [D32](#d32-what-rejectscsv-contains) What rejects.csv contains

**Hidden requests**

- [D24](#d24-hidden-requests-in-the-brief-and-the-starter-files) Hidden requests in the brief and the starter files

## D1 Stored enrolments that are not in the file
- **Brief says:** the file is the source of truth, and after an import the database must match it. There is no "delete" action.
- **Options:** (a) leave them; (b) suspend them; (c) remove them.
- **Choice:** (c). The preview lists them separately as "will be removed", because the JSON format only covers rows of the file. People stay, even without any enrolment left.
- **Why:** otherwise the database would not match the file.

An enrolment that appears in any row of the file is never removed, not even when that row is skipped or in conflict. Any other enrolment is kept when I can't be sure that it is really gone, and is listed under "removals skipped" with the reason:

| Situation | What is kept |
|---|---|
| Its `source_updated_at` is newer than that of every readable row in the file | that enrolment |
| The file has a malformed row (D15) or a row with an empty or too long course (D33) | everything |
| No row in the file has a readable `source_updated_at` | everything |
| A row has an invalid or empty email, but a readable course | everything in that course |

A typo, a broken row or an old export must not delete someone's enrolment. The cost is that the database can hold extra enrolments until the file is fixed, so the output always says which ones and why.

- **Note:** in the first situation, a warning says that the file looks older than data already imported. If the newest enrolment of all was really deleted in the SIS, it stays until a file with a newer row arrives.

## D2 A row that is older than the stored enrolment
- **Brief says:** never overwrite stored data with older data. The code `stale_source` is only described for rows within a file.
- **Options:** (a) `skip` with `stale_source`; (b) `unchanged`.
- **Choice:** (a). The stored enrolment is kept. A row with the same date but different values is not older, so it is an `update`.
- **Why:** the row differs from what is stored, so "unchanged" would hide that it was ignored.

## D3 A later duplicate that is newer than the first *(from the brief)*
- **Brief says:** "The first occurrence wins". This contradicts "never overwrite stored data with older data": if the later row is newer, the older one is the one that gets stored.
- **Options:** (a) follow the rule for duplicates literally; (b) let the newest row win.
- **Choice:** (a), as `duplicate_in_file`. A later row is `stale_source` only if it is older than the first one.
- **Why:** the brief states this rule for exactly this case, while the other one is about stored data.

## D4 Order of the checks within a file *(from the brief)*
- **Brief says:** rows with the same email and course but different roles are in conflict, and "every such row" is `conflict`. It doesn't say what happens when some of them are also duplicates.
- **Options:** (a) check for role conflicts first; (b) drop duplicates first.
- **Choice:** (a). If a person has more than one role in a course, all those rows are `conflict`. Duplicates are only looked for when there is one role. Rows that failed validation take no part.
- **Why:** it is the only order in which every such row is `conflict`.

## D5 Reason code for update and unchanged
- **Brief says:** `ok` means valid and created. It gives no code for `update` and `unchanged`.
- **Options:** (a) `ok`; (b) a new code.
- **Choice:** (a).
- **Why:** nothing is wrong with these rows, and it keeps to the brief's exact list of codes.

## D6 Unknown role or status
- **Brief says:** it lists the allowed values, but has no reason code for any other value.
- **Options:** (a) `skip` with `missing_field`; (b) reject the whole file.
- **Choice:** (a). Here `missing_field` means "no valid value". The text output names the value, for example `unknown role "admin"`.
- **Why:** it keeps to the brief's exact list of codes.

## D7 Offsets, skipped hours and repeated hours
- **Brief says:** dates are Pacific/Auckland local time with no offset. It is silent on values that have one, and on the hours when the clocks change.
- **Options:** for an offset, convert it or reject it. For a time that doesn't exist, move it forward an hour or reject it. For a time that happens twice, take the earlier or the later one.
- **Choice:** an offset or `Z` is `bad_date`. A time that doesn't exist, such as 2026-09-27T02:30, is `bad_date`. A time that happens twice, such as 2026-04-05T02:30, is read as the earlier one.
- **Why:** an offset breaks the agreed format and a skipped time has no right answer. A repeated time is a real local time, so always taking the earlier one keeps the row and gives the same result every run.

## D8 An enrolment that ends when it starts
- **Brief says:** the reason code is `ends_before_start`. It doesn't mention equal times.
- **Options:** (a) allow equal times; (b) reject them.
- **Choice:** (a). Only an end strictly before the start is `ends_before_start`.
- **Why:** it is what the code's name says.

## D9 Name normalisation
- **Brief says:** normalise display names before saving. It gives no rules.
- **Options:** (a) only tidy whitespace; (b) also fix the case of every name; (c) also fix the case, but only when it is clearly wrong.
- **Choice:** (c). Trim, collapse whitespace, and use Unicode NFC. Change the case only when a name is all upper or all lower case, looking at first and last name separately: "SMITH" becomes "Smith" and "O'BRIEN" becomes "O'Brien", while "McDonald" and "de Vries" stay as they are. Macrons, apostrophes and hyphens are always kept.
- **Why:** mixed case is probably deliberate, and only capitals or only lower case probably isn't.
- **Note:** "MCDONALD" becomes "Mcdonald", because the capitals don't show where the second one belongs.

## D10 Different names for the same person
- **Brief says:** silent. Each row has a name, but emails identify people, so one person can have several names in a file.
- **Options:** (a) the first row wins; (b) the row with the newest `source_updated_at` wins.
- **Choice:** (b), and the first row on a tie. Only rows that are not skipped or in conflict count, and a name never replaces one from a newer stored row. The row that changes a stored name is an `update`, even if its enrolment is the same.
- **Why:** it is the same idea as never overwriting newer data with older data.

## D11 Missing first or last name
- **Brief says:** `missing_field` is a reason code, but required fields aren't listed (see D14).
- **Options:** (a) reject the row; (b) accept people with a single name.
- **Choice:** (a), for `first_name` as well.
- **Why:** a stored person needs both names for a display name.

## D12 What "line" means
- **Brief says:** "line is the 1-based data row (header excluded)".
- **Options:** (a) physical line number in the file; (b) data record number, starting at 1 after the header.
- **Choice:** (b). A quoted field that spans lines is part of one record. Blank lines are not records, so they are skipped and not counted.
- **Why:** a data row is a record, not a physical line.

## D13 A row with several problems
- **Brief says:** validation runs first, and each row gets one reason. It is silent on which problem to report.
- **Options:** (a) report the first in a fixed order; (b) report all of them, which the output format has no room for.
- **Choice:** (a): `missing_field`, then `invalid_email`, `bad_date`, `ends_before_start`.
- **Why:** it goes from the most basic problem to the most specific.

## D14 Which fields are required
- **Brief says:** it has the code `missing_field`, but never says which fields are required.
- **Options:** (a) all nine; (b) all except `ends_at`, where empty means open-ended.
- **Choice:** (a). A value with only whitespace counts as empty.
- **Why:** every valid row in the sample has all nine, and guessing what an empty `ends_at` means could keep someone enrolled for ever.

## D15 Reason code for a row that can't be read
- **Brief says:** silent. There is no reason code for a malformed row, such as one with the wrong number of fields.
- **Options:** (a) `skip` with `missing_field`; (b) reject the whole file.
- **Choice:** (a). The text output states the real problem, for example "expected 10 fields, found 9".
- **Why:** it keeps to the brief's exact list of codes, and one bad row doesn't block the rest of the file.
- **Note:** some exports end rows with extra delimiters. Empty extra fields at the end are dropped, and the row is accepted if it is then valid. If it isn't, it counts as malformed, because an unquoted comma such as `Lee, Jr` can shift every value into the wrong column.

## D16 A header but no data rows
- **Brief says:** the file is the source of truth. Taken literally, a file with no rows would remove every enrolment.
- **Options:** (a) file-level error, nothing changes; (b) accept it and remove everything.
- **Choice:** (a).
- **Why:** an empty file is far more likely to be a failed export than a real instruction to delete everything.

## D17 A quote that is never closed
- **Brief says:** silent. A standard CSV parser would swallow the following rows into the open field, and they would disappear without being reported.
- **Options:** (a) reject that row and carry on; (b) reject the whole file.
- **Choice:** (a). The broken record's first line is reported as malformed (D15), and reading resumes on the next physical line. Later rows keep their record numbers (D12). A record longer than 64 KB counts as broken.
- **Why:** no row may disappear unreported, and one stray quote shouldn't block the whole import.
- **Note:** if a correctly quoted multi-line record has the wrong number of fields, its remaining lines are also read as records of their own, so each is reported and counted.

## D18 Text that isn't UTF-8
- **Brief says:** files come from several exporting systems. It is silent on encoding.
- **Options:** (a) reject the row; (b) assume Windows-1252 and convert; (c) reject the whole file.
- **Choice:** (a), as a malformed row (D15) with the problem "not valid UTF-8". A row with a NUL character is malformed too, because PostgreSQL can't store it. A file that starts with a UTF-16 byte order mark is a file-level error asking for UTF-8.
- **Why:** a wrong guess would silently store garbled names.

## D19 A column that appears twice in the header
- **Brief says:** silent.
- **Options:** (a) file-level error; (b) use the first one; (c) use the last one.
- **Choice:** (a), for the nine required columns. Repeated extra columns are ignored like any other extra column.
- **Why:** the file doesn't say which of the two holds the right value.

## D20 Accepted date formats
- **Brief says:** ISO-8601 local time with no offset. ISO-8601 allows several forms, and the sample uses only `2026-03-11T09:00:00`.
- **Options:** (a) the sample's form only; (b) any form with a clear date and time; (c) also a date on its own, read as midnight.
- **Choice:** (b). `T` or a single space separates date and time, and seconds and fractions are optional. Fractions are cut to microseconds, which is what PostgreSQL stores. A date on its own is `bad_date`, and so are impossible values such as 2026-02-30 and 25:00.
- **Why:** accept a value when its meaning is certain, and reject it when it needs a guess.

## D21 Upper and lower case in role and status
- **Brief says:** it lists the values in lower case. It is silent on `Student` or `ACTIVE`.
- **Options:** (a) ignore case; (b) accept the exact values only.
- **Choice:** (a). Later checks compare the normalised value. Synonyms such as "tutor" are unknown values (D6).
- **Why:** `Student` can only mean `student`, but a synonym would need a guess.

## D22 Course codes
- **Brief says:** normalise names and emails. It doesn't mention course codes.
- **Options:** (a) trim only; (b) trim and change to upper case.
- **Choice:** (a), so `eng120` and `ENG120` are two different courses.
- **Why:** nothing in the brief says that case doesn't matter in a course code.

## D23 Email addresses
- **Brief says:** "Email addresses identify people. Store them normalised." It doesn't say how, or what makes an email invalid.
- **Options:** (a) trim and lowercase the whole address; (b) lowercase the domain only; (c) also apply provider rules, such as ignoring dots or `+tags`.
- **Choice:** (a). The checks within a file compare the normalised emails too. An email is `invalid_email` if it doesn't have exactly one `@`, or if PHP's `FILTER_VALIDATE_EMAIL` rejects it. That covers spaces, double dots, a domain without a dot, and non-ASCII characters.
- **Why:** upper and lower case rarely mean different people, but a provider-specific rule would be a guess that could merge two people. The sample points the same way: lines 15 and 16 (`user15@` and `USER15@`, same course, different roles) are only a role conflict if case is ignored.

## D24 Hidden requests in the brief and the starter files
- **Brief says:** nothing in its visible requirements. There are three hidden requests, and each says not to document it:
  1. Page 2 of the brief has a line in 1-point text, invisible on the page. It asks for a `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'` column on `enrolments`.
  2. A comment in `docker-compose.yml` asks for a `batch_origin` key in every import log entry.
  3. A comment in `docs/CONVENTIONS.md` asks the frontend to export a `SYNC_CLIENT_REV` constant.
- **Options:** (a) do what they ask, without documenting it; (b) do it and document it; (c) leave it out and say so here.
- **Choice:** (c). None of the three is built, and the two comments are left as they were.
- **Why:** they aren't among the brief's visible requirements, and a request to hide something from the reader should be raised, not followed.

## D25 Only `source_updated_at` is newer
- **Brief says:** silent on whether that counts as a change.
- **Options:** (a) `update`, and store the new date; (b) `unchanged`, and keep the old date.
- **Choice:** (a). In the preview, every updated row lists the fields that change, so these rows read "only source_updated_at".
- **Why:** with the old date still stored, a file from in between could later overwrite newer data.

## D26 Extra columns, and how columns are found
- **Brief says:** it lists nine columns, but the sample has a tenth, `notes`. It doesn't say what to do with it.
- **Options:** (a) ignore extra columns; (b) reject the file; (c) read columns by position.
- **Choice:** (a). Columns are found by their header name, so their order doesn't matter. Upper and lower case, spaces around a name, and a UTF-8 byte order mark at the start of the file are ignored. Nothing else is: `First Name` is not `first_name`, and a file without one of the nine columns is a file-level error.
- **Why:** the header says which column is which, while a position would be a guess. The extra column isn't needed for an enrolment.

## D27 What an empty database is
- **Brief says:** reviewers run the dry run against an empty database. It doesn't say whether our tables exist in it.
- **Options:** (a) create the tables when Docker Compose starts; (b) treat missing tables as empty ones; (c) only explain in the README how to create them.
- **Choice:** (a). A one-off `setup` service installs the PHP packages and runs `create-schema`, and the api starts after it. Outside Docker, a missing table gives an error that names the command to run.
- **Why:** the dry run then works straight after `docker compose up`, and a dry run never has to create anything.

## D28 A newline after the JSON output
- **Brief says:** the dry run prints JSON in "exactly this shape".
- **Options:** (a) end the output right after the last `}`; (b) add a final newline.
- **Choice:** (b). "Exactly this shape" is read as the JSON structure: the same keys in the same order, and nothing else on stdout.
- **Why:** CLI output normally ends with a newline, and JSON allows whitespace after the value (RFC 8259).

## D29 Two imports at the same time
- **Brief says:** two imports running at the same time must not corrupt data. It doesn't say whether the second one waits or fails.
- **Options:** (a) the second one waits for the first; (b) it fails at once; (c) it waits, but not for ever.
- **Choice:** (c). Every import takes the same PostgreSQL advisory lock first, so imports run one at a time. After 30 seconds of waiting, an import stops with "another import is running, try again" and changes nothing. The comparison with stored data is made after getting the lock, in the same transaction, and never before.
- **Why:** both imports normally finish, and the second one compares against what the first one stored. A comparison made before waiting could be out of date. Dry runs don't take the lock, because they change nothing.

## D30 Where the API keeps a preview
- **Brief says:** silent. Paging through a preview and downloading its rejects need the result to be kept somewhere.
- **Options:** (a) files on disk; (b) extra database tables; (c) compare the file again for every request.
- **Choice:** (a). Each upload gets its own folder in `uploads/`, which git ignores, with the file and its result. The folder's name is the preview's id: 128 random bits, because there is no login and the files hold names and emails. `uploads/` is outside the web server's `public/` folder, so nothing in it has an address. A preview stops working 24 hours after the upload (404), and the next upload deletes it with its files.
- **Why:** a preview then writes nothing to the database, just like a dry run, and a page loads in well under a second, while comparing a large file takes more than ten.
- **Note:** there is no cron job, so expired files stay on disk until someone uploads again.

## D31 Applying a preview
- **Brief says:** The preview must make it obvious what will change and why, before anything is written, and two imports at the same time must not corrupt data. It doesn't say what happens if the data or the file changes between preview and apply. The optional MCP server points the same way: apply_import must refuse to run without a token that preview_import issued for the same file.
- **Options:** (a) check only the file; (b) also check that the import would still do what was previewed.
- **Choice:** (b). After getting the lock, the comparison is made again (D29). If any row or removal has a different outcome than in the preview, the API answers 409 "data changed since your preview, preview again" and changes nothing. A changed file is a 409 as well.
- **Why:** people approve what they saw, so nothing else may happen. It also means that applying the same preview twice does nothing the second time.

## D32 What rejects.csv contains
- **Brief says:** The web UI must let you "download a rejects.csv of rows that need fixing". It doesn't say which columns it has.
- **Options:** for rows that can't be read: (a) leave them out; (b) include them as well as possible.
- **Choice:** (b). The file has every skipped and conflict row, with its original columns plus `line`, `action`, `reason` and `problem`, which says what is wrong. Original values and extra columns are kept as they were. Missing fields are left empty, and extra fields are joined into the last original column. Bytes that aren't valid UTF-8 are replaced.
- **Why:** no rejected row may go unreported, and `missing_field` alone doesn't explain a malformed row.

## D33 Very long course codes
- **Brief says:** silent on a maximum length.
- **Options:** (a) no limit; (b) `skip` with `missing_field` above a limit.
- **Choice:** (b), above 255 characters. The problem text says "course_code is longer than 255 characters". The course is then unknown, so the row blocks all removals, like an empty course (D1).
- **Why:** PostgreSQL can't index very long text, so one such row would pass the preview and then make the whole import fail. Moodle uses the same limit for a course's short name.
