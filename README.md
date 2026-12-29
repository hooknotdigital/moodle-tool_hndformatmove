# Course format move (tool_hndformatmove)

Shows which course format each course uses, and moves courses from Tiles to Moodle's own Custom sections, with a way back.

This is the first release (0.1.0, beta). It has been run on throwaway test sites with made-up courses, on Moodle 4.5, 5.2 and 5.3, with Tiles 4.5.0.28 and 5.1.0.2. **It has not been run on a live site or on a copy of one.** Try it on a copy of your site first.

## Requirements

- Moodle 4.5 to 5.3
- PHP 8.1 or later

Tiles does not have to work. The report, the safe copy and the move also work when its files are missing. Only going back needs them.

## Installing

1. Unzip it so that the plugin sits in `admin/tool/hndformatmove` (on Moodle 5.1 and later, `public/admin/tool/hndformatmove`).
2. Visit Site administration > Notifications, or run `php admin/cli/upgrade.php`, to finish the install.

Cron must be running. The work is done in the background.

## Where to find it

Site administration > Courses > Course format move. Managers may use it.

- "See the course format report" (`tool/hndformatmove:view`) opens the pages. The report shows every course, hidden ones too.
- "Move courses to another format, and back" (`tool/hndformatmove:move`) gives the buttons. The person also needs `moodle/course:update` in each course. Courses without it are left alone.

The work is done with the rights of the person who presses Start, also when somebody else made the trial. If that person loses the permission, the run stops, and somebody else can press Carry on.

## What it does

- **Courses** lists every course with its format, sections, pictures, icons and active learners. It warns before anyone uninstalls Tiles, and says what is wrong with the installed version.
- **Try a move** makes a trial. It says what stays, what will look different and which courses are held, and changes nothing.
- **Start the move** moves the courses in the background, one at a time. You can stop after any course and carry on later.
- Before a course moves, the tool takes a **safe copy** of its pictures, icons and settings. You can also take copies without moving anything.
- **Go back** takes one course, some or all of them back to Tiles. Everything added or changed since the move stays. A course that changed is only taken back when you tick it.

## What stays and what changes

Sections, activities, grades, completion, restrictions, enrolments and hidden blocks stay as they are.

- With one section on each page, learners use the pages of single sections much more than in Tiles. A block that is hidden on the main page of the course is hidden on those pages too, unless it had a setting of its own there.
- Custom sections cannot show tile pictures or icons. The tool keeps them. Learners do not see them after the move.
- You choose one layout for all courses in a move: one section on each page, or all sections on one page.
- Names of hidden sections stay hidden.
- A section without a name shows as "New section".
- Moodle updates the "last changed" date of each course and writes "Course updated" in its log, under the name of the person who started the move.
- If your site enrols people by category, Moodle brings those enrolments up to date when a course is saved. That can add or remove people. The trial says so.

## What to know

- **Copies are not in course backups.** A backup made after the move has no tile pictures.
- **Removing this plugin deletes all copies.** While Tiles is installed, its own pictures are still there. If Tiles has been uninstalled, the copies are the only ones.
- **A copy holds what was there on its day.** If you mean to uninstall Tiles, take new copies just before.
- **Before you uninstall any format,** move its courses first, and download the list on the Courses page and keep it. It shows each course as it is now.
- If a course was moved twice, the first run still has its older copy. It says so and asks before it uses that one. The newer copy is under Kept copies.
- The tool never deletes anything that belongs to Tiles, and never deletes a copy by itself. A copy goes when its course is deleted, or when a backup is restored over the course.
- Deleting a section deletes its picture from the copies too.
- A course that now uses another format from someone else is held on its way back, because this tool cannot save what that format keeps.
- If a course fails, the others go on. The page says whether its format changed.
- A move that is cut off, for example by a restart of the server, is picked up again by itself. With cron every minute that took 4 to 10 minutes on our test sites. It takes up to an hour if your site keeps its locks as rows in the database (`db_record_lock_factory`). If it allows only one background task of a kind at a time (`task_adhoc_concurrency_limit` set to 1), we expect up to an hour on Moodle 5.2 and 5.3 and up to a day on 4.5. That comes from reading Moodle's code and was not measured. With both settings together it can take a day.
- On a busy site, move many courses in the evening. Moodle clears its course lists after each one.

## Privacy

The tool stores who made or started a run, what kind of run it was, its state and its dates. It does not keep who uploaded a picture. If a picture names an author, that name stays with the copy.

## Licence

GNU GPL v3 or later. Copyright 2026 Rohin Grover, Hooknot Digital.
