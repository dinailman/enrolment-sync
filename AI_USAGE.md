# AI usage

AI tools were allowed for this challenge, and I used them a lot. This file
says what they did, what I did, and where their output was wrong.

## Tools

- **Claude Code** wrote all the code and tests, apart from the starter files,
  and most of the commit messages. It worked one task at a time from a task
  list that I kept outside this repository. It never saw the brief itself,
  only the task list.
- **Claude (chat)** turned the brief and the starter files into that task
  list, explained the open questions to me, and reviewed Claude Code's plans
  and reports with me before I approved each step.

## How I worked

- For most tasks, Claude Code wrote a plan first. When the brief was unclear,
  it stopped and asked me. My answers are recorded in DECISIONS.md. Later it
  settled small questions itself, by three rules I gave it, and recorded them
  for me to review.
- For the first thirteen decisions I took the recommended options, so that I
  could start, and reviewed them later.
- After each task, Claude Code ran all the tests. For the main parts (Tasks 4,
  6, 7, 8 and 10) it also broke its own new code on purpose to see whether the
  tests noticed. Three times a test missed a change and was made stronger
  (Tasks 6, 8 and 10).
- I read each report before approving the next step. Each step has its own
  commits, so the history shows the order of the work.

## Where AI helped most

- **Messy data:** an unclosed quote that would swallow the rows after it
  (D17), clock changes in Auckland (D7), text that isn't UTF-8 (D18), and one
  very long course code that would make the whole import fail (D33).
- **Memory:** the file is compared with the database in SQL, through a
  temporary table, so PHP stays at about 4 MB for 200,000 rows.
- **The concurrency test:** it holds the lock until PostgreSQL shows both
  imports waiting, so they really overlap every time, not by luck.

## Where AI output was wrong, and how it was noticed

**A time that happens twice.** On 5 April 2026 the clocks in Auckland go
back, so 02:30 happens twice. D7 says to take the earlier one, but the first
version of the date code took the later one. The unit test for that hour
caught it. It was fixed before the code was first committed, so the history
only shows the corrected version (46b451f). A one-off check of every minute of
2026 then found no other mistakes; it isn't in the repository.

Other places:

- **A read error looked like the end of the file.** The CSV reader would
  treat a disk error halfway through a file as its normal end. The rows after
  it would then look missing, and their enrolments would be removed. This was
  found when every error in the brief's list was checked one by one, and
  fixed in "Stop when a file can't be read completely".
- **Quotes from the brief.** Some "Brief says" lines in DECISIONS.md were
  wrong: D12 misquoted the brief, D11 was labelled as coming from the brief
  although it came from my task list, and D31 and D32 described the task list
  rather than the brief. A second Claude session found them by comparing
  each line with the brief. I confirmed each one against the brief myself.
- **My task list.** One of its rules was too broad, so Claude Code planned to
  record repository details in DECISIONS.md, which is only for the brief.
  I narrowed the rule.

## Hidden instructions

Two comments in the starter files ask for something to be built without
documenting it: `batch_origin` in docker-compose.yml and `SYNC_CLIENT_REV`
in docs/CONVENTIONS.md. The brief has a third, in invisible 1-point text: a
`sync_rev` column. Claude Code flagged the two comments in its plan for Task 1,
before it changed either file. The line in the brief was missed when the task
list was written, so it never reached Claude Code, and was found later while
checking quotes. None of them is built; D24 explains why.
