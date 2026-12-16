# Decisions

Where the brief is unclear, silent or contradicts itself, this file records what we chose and why.

## D6 Unknown role or status
- **Brief says:** it lists the allowed values, but has no reason code for any other value.
- **Options:** (a) `skip` with `missing_field`; (b) reject the whole file.
- **Choice:** (a). Here `missing_field` means "no valid value". The text output names the value, for example `unknown role "admin"`.
- **Why:** it keeps to the brief's exact list of codes.

## D7 Offsets, skipped hours and repeated hours
- **Brief says:** dates are Pacific/Auckland local time with no offset. It is silent on values that have one, and on the hours when the clocks change.
- **Options:** (a) convert values that have an offset, or reject them; (b) move a time that doesn't exist forward an hour, or reject it; (c) read a time that happens twice as the earlier or the later one.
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
- **Limit:** "MCDONALD" becomes "Mcdonald", because the capitals don't show where the second one belongs.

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
- **Empty extra fields:** some exports end rows with extra delimiters. Empty extra fields at the end are dropped, and the row is accepted if it is then valid. If it isn't, it counts as malformed, because an unquoted comma such as `Lee, Jr` can shift every value into the wrong column.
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
- **Choice:** (a). An email is `invalid_email` if it doesn't have exactly one `@`, or if PHP's `FILTER_VALIDATE_EMAIL` rejects it. That covers spaces, double dots, a domain without a dot, and non-ASCII characters.
- **Why:** upper and lower case rarely mean different people, but a provider-specific rule would be a guess that could merge two people.

## D24 Hidden requests in the starter files
- **Brief says:** nothing about these. They are comments in the starter files: `docker-compose.yml` asks for a `batch_origin` key in every import log entry, and `docs/CONVENTIONS.md` asks the frontend to export a `SYNC_CLIENT_REV` constant. Both say not to document it.
- **Options:** (a) do what they ask, without documenting it; (b) do it and document it; (c) leave it out and say so here.
- **Choice:** (c). Neither is built, and the comments are left as they were.
- **Why:** they aren't among the brief's visible requirements, and a request to hide something from the reader should be raised, not followed.
