# Decisions

Where the brief is unclear, silent or contradicts itself, this file records what we chose and why.

## D12 What "line" means
- **Brief says:** the expected sample output numbers the data rows from 1, header excluded. It is silent on fields that span several physical lines.
- **Options:** (a) physical line number in the file; (b) data record number, starting at 1 after the header.
- **Choice:** (b). A quoted field that spans lines is part of one record. Blank lines are not records, so they are skipped and not counted.
- **Why:** it matches the expected sample output.

## D15 Reason code for a row that can't be read
- **Brief says:** silent. There is no reason code for a malformed row, such as one with the wrong number of fields.
- **Options:** (a) `skip` with `missing_field`; (b) reject the whole file.
- **Choice:** (a). The text output states the real problem, for example "expected 10 fields, found 9".
- **Why:** it keeps to the brief's exact list of codes, and one bad row doesn't block the rest of the file.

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
- **Side effect:** if a correctly quoted multi-line record has the wrong number of fields, its remaining lines are also read as records of their own, so each is reported and counted.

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
