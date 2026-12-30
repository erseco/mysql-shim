#!/usr/bin/env node
// Moodle's own flows on a Playground site in the MySQL dialect mode (?db=mysql), with the
// database read back before and after the page is reloaded:
//
//   login, self-enrolment, a quiz attempt, the gradebook, global search, a course backup
//   restored as a new course; and, on a site of its own, a plugin installed at an older
//   release with data and then upgraded to the newer one.
//
//   node core-flows.mjs --base http://127.0.0.1:8185 --arm b0 --playground <checkout> \
//        --bridge-sha <checksum> --plugins plugins.json --artifacts <dir> --out <dir> \
//        [--only site,upgrade] [--moodle 5.3] [--headed] [--trace <file.jsonl>] [--control] \
//        [--browser chromium|firefox|webkit]
//
// Writes <out>/core-<arm>.json. A stage is pass, fail or partial; a stage that did less
// than it means says so.
//
// --control: the site is a Moodle on a real MySQL (see native-lib.mjs), not the bridge.
//
// --trace, on an arm built from a copy of the bridge that tests/workload/instrument.php of
// the bridge has instrumented: keeps every statement that the site got, one JSON object a
// line, with the stage as "step" and "harness": true on the requests of this runner's own
// PHP page. The trace of another flow than "site" goes to <file>.<flow>. It has the values
// of the statements: it is working material, not something to publish.

import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { blueprint, differences, elapsed, encode, launch, look, moodleFrame, newSite, open, parseArgs, phpLog, probe, reload, serveArtifacts, shellLog, storeNow, traceReader, traceRequests, visit } from "./lib.mjs";

const options = parseArgs(process.argv.slice(2), { moodle: "5.3", arm: "arm", browser: "chromium" });
for (const key of ["base", "playground", "plugins", "artifacts", "out", "bridge-sha"]) {
  if (!options[key]) {
    process.stderr.write(`core-flows.mjs: --${key} is required (see the head of the file)\n`);
    process.exit(2);
  }
}
const webRoot = Number(options.moodle) >= 5.1 ? "/www/moodle/public" : "/www/moodle";
const only = options.only ? String(options.only).split(",") : ["site", "upgrade"];
const inventory = JSON.parse(readFileSync(options.plugins, "utf8"));
mkdirSync(options.out, { recursive: true });
const file = join(options.out, `core-${options.arm}.json`);
// A run of one flow (--only) keeps what an earlier run wrote of the other.
const earlier = existsSync(file) ? JSON.parse(readFileSync(file, "utf8")).flows : {};
const results = { arm: options.arm, base: options.base, moodle: options.moodle, mode: options.control ? "native PHP on a MySQL server, no bridge" : "?db=mysql", bridgeSha256: options.control ? null : options["bridge-sha"], flows: earlier };
const save = () => writeFileSync(file, `${JSON.stringify(results, null, 1)}\n`);
const must = (condition, message) => {
  if (!condition) throw new Error(message);
};

class PhpError extends Error {
  constructor(answer) {
    super(answer.error?.message || answer.fatal?.message || (answer.raw ? `the probe answered: ${String(answer.raw).slice(0, 600)}` : `PHP ended the request by itself (exit) without an error; it had printed: ${String(answer.output || answer.printedBefore || "").replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").slice(0, 1200)}`));
    this.php = answer.error?.message ? answer.error : answer.fatal || { raw: answer.raw, output: answer.output, wholeAnswer: JSON.stringify(answer).slice(0, 3000) };
  }
}

// One site and the tools to drive it. `stage` writes down what happened.
async function site(browser, name, query) {
  const flow = { stages: [], sqlErrors: [], started: new Date().toISOString() };
  results.flows[name] = flow;
  const { context, page, log } = await newSite(browser, options.base, options.playground);
  const t = {
    page,
    flow,
    frame: () => moodleFrame(page),
    visit: (path, timeout) => visit(page, path, timeout),
    look: () => look(page),
    async php(code, args = {}, timeout) {
      const answer = await probe(page, { do: "code", args: { ...args, code } }, timeout);
      if (!answer.ok) throw new PhpError(answer);
      return answer.result;
    },
    async sql(list) {
      const answer = await probe(page, { sql: list });
      if (!answer.ok) throw new PhpError(answer);
      const bad = answer.answers.find((a) => a?.error);
      if (bad) throw new PhpError({ error: bad.error });
      return answer.answers;
    },
    async state(row) {
      const answer = await probe(page, { do: "state", args: { component: row.component, tables: row.archive.tables } });
      if (!answer.ok) throw new PhpError(answer);
      return answer.state;
    },
    async stage(title, run) {
      const from = Date.now();
      const entry = { stage: title, status: "pass" };
      // What the site got until now belongs to the stage before; from here on, to this one.
      await t.trace?.read(title).catch(() => {});
      try {
        Object.assign(entry, (await run()) || {});
      } catch (error) {
        entry.status = "fail";
        entry.error = String(error.message).slice(0, 3000);
        if (error.php) {
          entry.php = error.php;
          if (error.php.sql || /dml|ddl/.test(error.php.class || "")) flow.sqlErrors.push({ stage: title, ...error.php });
        }
      }
      entry.seconds = elapsed(from);
      flow.stages.push(entry);
      save();
      process.stderr.write(`  ${title}: ${entry.status}${entry.error ? ` — ${entry.error.split("\n")[0].slice(0, 200)}` : ""} (${entry.seconds}s)\n`);
      return entry.status !== "fail";
    },
    async boot() {
      await open(page, query, 900_000);
      const answer = await probe(page, { do: "identity" });
      if (!answer.ok) throw new PhpError(answer);
      const id = answer.identity;
      must(id.driver === (options.control ? "mysqli_native_moodle_database" : "mysqli_sqlite_moodle_database"), `the site runs on ${id.driver}`);
      must(options.control || id.library.installedSha256 === options["bridge-sha"], `the site runs the bridge ${id.library?.installedSha256}`);
      flow.identity = id;
      if (options.trace) {
        must(id.library.traceFile, "--trace needs an arm built from an instrumented copy of the bridge");
        t.trace = traceReader(page);
      }
      t.course = Number((await t.sql(["SELECT id FROM {course} WHERE shortname = 'SMOKE'"]))[0][0][0]);
      return { driver: id.driver, server: id.server, engineFile: id.library?.engineFile, installedSha256: id.library?.installedSha256, statements: id.library?.statements };
    },
    // PHP's error log until now: a reload of the page empties it in the browser.
    async log() {
      flow.phpLog = [...new Set([...(flow.phpLog || []), ...(await phpLog(page))])];
    },
    // What a page shows: the text of its tables or main part, and the numbers in its fields.
    async shows(path, selector = "#region-main") {
      const seen = await visit(page, path);
      // Until the page's own scripts are done, as Moodle's acceptance tests wait: a chart
      // and its table of numbers come from one.
      await moodleFrame(page).waitForFunction(() => !globalThis.M?.util?.pending_js?.length, null, { timeout: 20_000 }).catch(() => {});
      const read = await moodleFrame(page).evaluate((wanted) => ({
        text: [...document.querySelectorAll(wanted)].map((e) => e.textContent.replace(/\s+/g, " ").trim()).join(" | ").slice(0, 6000),
        fields: [...document.querySelectorAll("input[type=text], input[type=number]")].filter((e) => /^-?\d+([.,]\d+)?$/.test(e.value)).map((e) => `${e.name || e.id}=${e.value}`).slice(0, 60),
      }), selector);
      return { path: seen.path.replace(/sesskey=[A-Za-z0-9]+/g, "sesskey=…"), failure: seen.failure, ...read };
    },
    async close() {
      await t.log();
      if (t.trace) {
        await t.trace.read("end").catch(() => {});
        const lines = t.trace.lines.map((line) => JSON.parse(line));
        const to = name === "site" ? String(options.trace) : `${options.trace}.${name}`;
        writeFileSync(to, lines.map((line) => `${JSON.stringify(traceRequests.has(line.request) ? { ...line, harness: true } : line)}\n`).join(""), { mode: 0o600 });
        const ofHarness = lines.filter((line) => traceRequests.has(line.request));
        flow.trace = { statements: lines.length, requests: new Set(lines.map((line) => line.request)).size, statementsOfTheHarness: ofHarness.length, requestsOfTheHarness: new Set(ofHarness.map((line) => line.request)).size, database: flow.identity?.dbname ?? null, steps: [...new Set(lines.map((line) => line.step || ""))] };
      }
      flow.blockedRequests = [...log.blocked].slice(0, 40);
      flow.answeredLocally = [...log.answeredLocally];
      flow.consoleErrors = [...new Set(log.console)].slice(0, 20);
      flow.shellLogTail = (await shellLog(page).catch(() => "")).slice(-2000);
      save();
      await context.close().catch(() => {});
    },
  };
  return t;
}

async function logout(t) {
  const key = await t.frame().evaluate(() => globalThis.M?.cfg?.sesskey);
  await t.visit(`/login/logout.php?sesskey=${key}`);
}

// Through the login form. Returns who the page says is logged in.
async function login(t, username, password) {
  await t.visit("/login/index.php");
  const frame = t.frame();
  // A script of the page builds the password field again inside its show/hide control: what
  // is typed before that is lost, and the login is refused.
  await frame.locator(".toggle-sensitive-wrapper #password").waitFor({ timeout: 15_000 }).catch(() => {});
  await frame.locator("#username").fill(username);
  await frame.locator("#password").fill(password);
  const moved = frame.waitForNavigation({ waitUntil: "load", timeout: 120_000 });
  await frame.locator("#loginbtn").click();
  await moved;
  const page = await t.look();
  must(!page.failure, `after the login: ${page.failure}`);
  must(!/\/login\/index\.php/.test(page.path), `the login of ${username} was refused; the page says: ${page.text.replace(/\s+/g, " ").slice(0, 500)}`);
  const profile = await t.visit("/user/profile.php");
  must(!profile.failure, `the profile after the login: ${profile.failure}`);
  return { path: page.path, profilePath: profile.path, who: (await t.frame().locator("h1").first().innerText().catch(() => "")).replace(/\s+/g, " ").trim().slice(0, 120), profileText: profile.text.replace(/\s+/g, " ").slice(0, 400) };
}

// ---- the site flows ---------------------------------------------------------------

const QUIZ = readFileSync(new URL("./quiz.inc", import.meta.url), "utf8");

async function siteFlows(browser, artifacts) {
  const query = `moodle=${options.moodle}&db=mysql&blueprint=${encode(
    blueprint({
      webRoot,
      probeUrl: artifacts.url("b8probe.php"),
      siteName: "Bridge core flows",
      steps: [{ step: "addModule", module: "page", course: "SMOKE", section: 1, name: "Fotosíntesis", intro: "Apuntes de biología", content: "<p>La fotosíntesis convierte la luz en energía química. Ocurre en los cloroplastos.</p>", contentformat: 1 }],
    }),
  )}`;
  const t = await site(browser, "site", query);
  // Statements whose answers must be the same after the reload, gathered stage by stage.
  const kept = [];
  const keep = async (list) => {
    const answers = await t.sql(list);
    list.forEach((sql, i) => kept.push({ sql, answer: answers[i] }));
    return answers;
  };
  try {
    let go = await t.stage("boot", () => t.boot());

    go = go && (await t.stage("login", async () => {
      await logout(t);
      const seen = await login(t, "avila", "Student1234!");
      must(/Ávila/.test(seen.who + seen.profileText), `after the login the profile page says: ${JSON.stringify(seen)}`);
      const [[user], [events]] = await keep([
        "SELECT username, firstname, lastname FROM {user} WHERE username = 'avila' AND currentlogin > 0",
        "SELECT COUNT(*) FROM {logstore_standard_log} l JOIN {user} u ON u.id = l.userid WHERE u.username = 'avila' AND l.eventname LIKE '%user_loggedin'",
      ]);
      must(user?.[0] === "avila" && Number(events[0]) >= 1, "the login is not in the database");
      return { ...seen, loginEvents: Number(events[0]) };
    }));

    go = go && (await t.stage("enrolment", async () => {
      await t.php(
        `require_once($CFG->dirroot . '/user/lib.php');
         user_create_user((object) ['username' => 'pena', 'firstname' => 'Íñigo', 'lastname' => 'Peña', 'email' => 'pena@example.com', 'password' => 'Student1234!', 'mnethostid' => $CFG->mnet_localhost_id, 'confirmed' => 1], true, false);
         $plugin = enrol_get_plugin('self');
         $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self']);
         if (!$instance) { $instance = $DB->get_record('enrol', ['id' => $plugin->add_default_instance($course)], '*', MUST_EXIST); }
         $plugin->update_status($instance, ENROL_INSTANCE_ENABLED); return true;`,
      );
      await logout(t);
      await login(t, "pena", "Student1234!");
      const page = await t.visit(`/enrol/index.php?id=${t.course}`);
      must(!page.failure, `the enrolment page: ${page.failure}`);
      let how = "through the page";
      let after = page;
      try {
        const enrolled = async () => Number((await t.sql([`SELECT COUNT(*) FROM {user_enrolments} ue JOIN {user} u ON u.id = ue.userid JOIN {enrol} e ON e.id = ue.enrolid WHERE u.username = 'pena' AND e.courseid = ${t.course}`]))[0][0][0]) === 1;
        await t.frame().locator('input[type="submit"][value*="Enrol"], button:has-text("Enrol me")').first().click({ timeout: 20_000 });
        // Newer releases ask in a dialog first.
        const confirm = t.frame().locator('.modal.show [data-action="save"], .modal.show button.btn-primary').first();
        if (await confirm.isVisible({ timeout: 5000 }).catch(() => false)) await confirm.click();
        for (let i = 0; i < 60 && !(await enrolled()); i++) await new Promise((done) => setTimeout(done, 1000));
        must(await enrolled(), "the page did not enrol the user in 60 s");
        after = await t.look();
        must(!after.failure, `after enrolling: ${after.failure}`);
      } catch (error) {
        how = `through the plugin's API, because the page did not do it: ${String(error.message).split("\n")[0].slice(0, 300)}`;
        await t.php(
          `$user = $DB->get_record('user', ['username' => 'pena'], '*', MUST_EXIST); \\core\\session\\manager::set_user($user);
           $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self'], '*', MUST_EXIST);
           if (!$DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id])) { enrol_get_plugin('self')->enrol_self($instance); } return true;`,
        );
      }
      const [[row], roles] = await keep([
        `SELECT e.enrol, ue.status FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid JOIN {user} u ON u.id = ue.userid WHERE u.username = 'pena' AND e.courseid = ${t.course}`,
        `SELECT u.username, r.shortname FROM {role_assignments} ra JOIN {context} c ON c.id = ra.contextid JOIN {role} r ON r.id = ra.roleid JOIN {user} u ON u.id = ra.userid WHERE c.contextlevel = 50 AND c.instanceid = ${t.course} ORDER BY u.username`,
      ]);
      must(row?.[0] === "self", "the user is not enrolled through self-enrolment");
      must(roles.some(([name, role]) => name === "pena" && role === "student"), "the user has no student role in the course");
      return { status: how === "through the page" ? "pass" : "partial", reason: how === "through the page" ? undefined : how, how, landed: after.path, enrolledInCourse: roles.length };
    }));

    go = go && (await t.stage("quiz attempt", async () => {
      const quiz = await t.php(QUIZ);
      await logout(t);
      await login(t, "avila", "Student1234!");
      let how = "through the pages";
      let reviewShowsGrade = null;
      try {
        const view = await t.visit(`/mod/quiz/view.php?id=${quiz.cmid}`);
        must(!view.failure, `the quiz: ${view.failure}`);
        const click = async (locator) => {
          const moved = t.frame().waitForNavigation({ waitUntil: "load", timeout: 120_000 });
          await locator.first().click();
          await moved;
          const page = await t.look();
          must(!page.failure, `the quiz attempt: ${page.failure}`);
          return page;
        };
        await click(t.frame().getByRole("button", { name: /Attempt quiz/i }));
        await t.frame().getByLabel("True", { exact: true }).check();
        await click(t.frame().locator('input[name="next"], button[name="next"]'));
        // The summary: the button opens a confirmation, whose button submits.
        await t.frame().getByRole("button", { name: /Submit all and finish/i }).first().click();
        const review = await click(t.frame().locator('.modal.show [data-action="save"], .modal.show button.btn-primary'));
        const [[finished]] = await t.sql(["SELECT COUNT(*) FROM {quiz_attempts} a JOIN {user} u ON u.id = a.userid WHERE u.username = 'avila' AND a.state = 'finished'"]);
        must(Number(finished[0]) === 1, `the pages did not finish the attempt (the last page is ${review.path})`);
        reviewShowsGrade = /10\.00/.test(review.text);
      } catch (error) {
        how = `through Moodle's API, because the pages failed: ${String(error.message).slice(0, 400)}`;
        await t.php(
          `require_once($CFG->dirroot . '/mod/quiz/locallib.php');
           $student = $DB->get_record('user', ['username' => 'avila'], '*', MUST_EXIST); \\core\\session\\manager::set_user($student);
           $quiz = $DB->get_record('quiz', ['id' => $args['quiz']], '*', MUST_EXIST);
           if ($open = $DB->get_records('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $student->id])) { foreach ($open as $o) { quiz_delete_attempt($o, $quiz); } }
           $settings = \\mod_quiz\\quiz_settings::create($quiz->id, $student->id);
           $started = quiz_prepare_and_start_new_attempt($settings, 1, null, false, [], [], $student->id);
           $attempt = \\mod_quiz\\quiz_attempt::create($started->id);
           $attempt->process_submitted_actions(time(), false, [1 => ['answer' => '1']]);
           $attempt->process_submit(time(), false); $attempt->process_grade_submission(time()); return true;`,
          { quiz: quiz.quiz },
        );
      }
      const [[row], [question], [stored]] = await keep([
        "SELECT u.username, a.state, a.sumgrades, g.grade FROM {quiz_attempts} a JOIN {quiz_grades} g ON g.quiz = a.quiz AND g.userid = a.userid JOIN {user} u ON u.id = a.userid",
        "SELECT q.name, q.qtype, v.version FROM {question} q JOIN {question_versions} v ON v.questionid = q.id WHERE q.name = 'Sum check'",
        "SELECT filename, filesize FROM {files} WHERE component = 'mod_quiz' AND filearea = 'intro' AND filename = 'sum.txt'",
      ]);
      must(row?.[0] === "avila" && row[1] === "finished" && Number(row[2]) === 1 && Number(row[3]) === 10, `the attempt reads ${JSON.stringify(row)}`);
      must(question?.[1] === "truefalse" && Number(stored?.[1]) === 5, "the question or its file is not stored");
      t.quiz = quiz;
      return { status: how === "through the pages" ? "pass" : "partial", reason: how === "through the pages" ? undefined : how, how, reviewShowsGrade, attempt: row };
    }));

    go = go && (await t.stage("gradebook", async () => {
      const grades = { avila: [7.125, 10], garcia: [9.99999, 0], nunez: [10, 10] };
      // Each step is written down first, so that a request that PHP ends by itself says where.
      await t.php(
        `require_once($CFG->libdir . '/gradelib.php');
         $step = fn($what) => file_put_contents($CFG->dataroot . '/b8-step.txt', $what);
         foreach (['Oral', 'Escrito'] as $number => $name) {
             $step("insert the grade item $name");
             $item = new grade_item(['courseid' => $course->id, 'itemtype' => 'manual', 'itemname' => $name, 'grademax' => 10], false);
             $item->insert('manual');
             foreach ($args['grades'] as $username => $values) {
                 $step("grade $username in $name");
                 $item->update_final_grade($DB->get_field('user', 'id', ['username' => $username]), $values[$number], 'manual');
             }
         }
         $step('regrade the course'); grade_regrade_final_grades($course->id); $step('done'); return true;`,
        { grades },
      ).catch(async (error) => {
        const reached = await t.php(`return @file_get_contents($CFG->dataroot . '/b8-step.txt');`).catch(() => null);
        error.message += ` | last step started: ${reached}`;
        throw error;
      });
      await logout(t);
      await login(t, "admin", "password");
      const [rows] = await keep([
        `SELECT u.username, MAX(CASE WHEN i.itemname = 'Oral' THEN g.finalgrade END) AS oral,
                MAX(CASE WHEN i.itemname = 'Escrito' THEN g.finalgrade END) AS escrito,
                MAX(CASE WHEN i.itemmodule = 'quiz' THEN g.finalgrade END) AS quiz,
                MAX(CASE WHEN i.itemtype = 'course' THEN g.finalgrade END) AS total
           FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid JOIN {user} u ON u.id = g.userid
          WHERE i.courseid = ${t.course} GROUP BY u.username ORDER BY u.username`,
      ]);
      const avila = rows.find(([name]) => name === "avila");
      must(avila && Number(avila[1]) === 7.125 && Number(avila[2]) === 10 && Number(avila[3]) === 10 && Number(avila[4]) === 27.125, `the grades of avila read ${JSON.stringify(avila)}`);
      const report = await t.visit(`/grade/report/grader/index.php?id=${t.course}`);
      must(!report.failure, `the grader report: ${report.failure}`);
      // The table is in the page before the page's scripts show it, so its text is read
      // whether it is visible or not. The numbers were checked in the database above.
      const table = ((await t.frame().locator("table#user-grades, table.gradereport-grader-table").first().textContent({ timeout: 15_000 }).catch(() => "")) || "").replace(/\s+/g, " ");
      const shown = { graderNamesTheStudent: /Ávila/.test(table), graderShowsTheTotal: /27\.1[23]/.test(table), graderTable: table.slice(0, 500) };
      const user = await t.visit(`/grade/report/user/index.php?id=${t.course}`);
      must(!user.failure, `the user report: ${user.failure}`);
      // Found in another case and without the accents, with the comparison that Moodle
      // builds for it (sql_like, not case-sensitive, not accent-sensitive), as on MySQL.
      const search = await t.php(
        `$out = [];
         foreach (['NÚÑEZ', 'nuñez', 'NUNEZ', 'avila', 'ÁVILA'] as $q) {
             $like = $DB->sql_like('lastname', ':q', false, false);
             $out[] = ['q' => $q, 'sql' => "SELECT username FROM {user} WHERE $like", 'found' => array_values($DB->get_fieldset_select('user', 'username', $like, ['q' => '%' . $DB->sql_like_escape($q) . '%']))];
         }
         return $out;`,
      );
      const wrong = search.filter((one) => one.found.length !== 1);
      must(!wrong.length, `the search without accents finds: ${JSON.stringify(wrong)}`);
      const thin = shown.graderNamesTheStudent && shown.graderShowsTheTotal ? null : "the grades are right in the database, but the grader report's table was not read with the student and the total in it";
      return { status: thin ? "partial" : "pass", reason: thin || undefined, rows, ...shown, searchedWithoutAccents: search };
    }));

    // Where the decimals of the gradebook and the quiz end up: on the pages, in the fields of
    // the forms, in what the web service of the user report answers. Nothing is judged here:
    // it is for comparing one arm with another.
    go = go && (await t.stage("decimals shown", async () => {
      const ids = await t.php(
        // Moodle rounds "now" to a hundred seconds when it asks who is enrolled, so somebody
        // enrolled a moment ago is or is not on these pages by the clock. Not here.
        `$DB->execute('UPDATE {user_enrolments} SET timestart = timestart - 200 WHERE timestart > 0');
         return ['avila' => (int) $DB->get_field('user', 'id', ['username' => 'avila']), 'oral' => (int) $DB->get_field('grade_items', 'id', ['itemname' => 'Oral', 'courseid' => $course->id])];`,
      );
      const pages = {};
      const show = async (name, path, selector) => {
        pages[name] = await t.shows(path, selector).catch((error) => ({ path, error: String(error.message).split("\n")[0].slice(0, 300) }));
      };
      await show("grader report", `/grade/report/grader/index.php?id=${t.course}`, "table#user-grades, table.gradereport-grader-table");
      await show("user report", `/grade/report/user/index.php?id=${t.course}&userid=${ids.avila}`, "table.user-grade, table.generaltable");
      await show("gradebook setup", `/grade/edit/tree/index.php?id=${t.course}`, "table#grade_edit_tree_table, table.setup-grades");
      await show("single view", `/grade/report/singleview/index.php?id=${t.course}&item=grade&itemid=${ids.oral}`, "table");
      await show("quiz report", `/mod/quiz/report.php?id=${t.quiz.cmid}&mode=overview`, "table#attempts, table.generaltable");
      await show("quiz questions", `/mod/quiz/edit.php?cmid=${t.quiz.cmid}`, ".maxgrade, .totalpoints, .statusdisplay, .instancemaxmark");
      await show("quiz settings", `/course/modedit.php?update=${t.quiz.cmid}&return=1`, "#none");
      await show("question form", `/question/bank/editquestion/question.php?id=${t.quiz.question}&cmid=${t.quiz.cmid}&returnurl=%2F`, "#none");
      const service = await t.php(
        `$answer = \\core_external\\external_api::clean_returnvalue(\\gradereport_user\\external\\user::get_grade_items_returns(), \\gradereport_user\\external\\user::get_grade_items($course->id, $args['user']));
         return array_map(fn($i) => array_intersect_key((array) $i, array_flip(['itemname', 'itemtype', 'weightraw', 'graderaw', 'grademin', 'grademax', 'gradeformatted', 'percentageformatted'])), $answer['usergrades'][0]['gradeitems']);`,
        { user: ids.avila },
      ).catch((error) => ({ error: String(error.message).slice(0, 300) }));
      const stored = await t.sql([
        `SELECT i.itemtype, i.itemname, i.grademax, i.grademin, i.gradepass, i.multfactor, i.plusfactor, i.aggregationcoef2 FROM {grade_items} i WHERE i.courseid = ${t.course} ORDER BY i.sortorder`,
        `SELECT u.username, i.itemname, g.rawgrade, g.finalgrade, g.aggregationweight FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid JOIN {user} u ON u.id = g.userid WHERE i.courseid = ${t.course} ORDER BY u.username, i.sortorder`,
        "SELECT grade, sumgrades FROM {quiz}",
        "SELECT defaultmark, penalty FROM {question} WHERE name = 'Sum check'",
      ]);
      const broken = Object.entries(pages).filter(([, page]) => page.error || page.failure).map(([name]) => name);
      return { status: broken.length ? "partial" : "pass", reason: broken.length ? `not read: ${broken.join(", ")}` : undefined, pages, service, stored };
    }));

    go = go && (await t.stage("global search", async () => {
      const search = await t.php(
        `set_config('enableglobalsearch', 1); set_config('searchengine', 'simpledb');
         $engines = array_keys(\\core\\plugininfo\\search::get_enabled_plugins() ?: []);
         $manager = \\core_search\\manager::instance(true);
         $engine = $manager->get_engine();
         $indexed = $manager->index(true);
         $seen = [];
         foreach (['fotosíntesis', 'fotosintesis', 'FOTOSINTESIS', 'cloroplastos', 'luz energía', 'ausente'] as $q) {
             ob_start(); $DB->set_debug(true);
             try { $docs = $manager->search((object) ['q' => $q], 0); $error = null; }
             catch (Throwable $e) { $docs = []; $error = b8_error($e); }
             $DB->set_debug(false); $printed = ob_get_clean();
             // Only the statements on the index say what the engine asked for.
             $statements = array_values(array_unique(array_filter(array_map(fn($c) => trim(html_entity_decode(strip_tags($c), ENT_QUOTES)), explode('<hr />', $printed)), fn($c) => str_contains($c, 'search_simpledb_index'))));
             $seen[] = ['q' => $q, 'titles' => array_values(array_map(fn($d) => $d->get('title'), $docs)), 'error' => $error, 'statements' => $statements];
         }
         $index = [];
         foreach ($DB->get_recordset_sql('SHOW INDEX FROM {search_simpledb_index}') as $row) { $row = array_change_key_case((array) $row); $index[] = $row['key_name'] . ' ' . $row['index_type'] . ' ' . $row['column_name']; }
         return ['engineClass' => get_class($engine), 'fulltextSupported' => $DB->is_fulltext_search_supported(), 'serverReady' => $engine->is_server_ready(),
                 'indexed' => $indexed, 'rowsInIndex' => $DB->count_records('search_simpledb_index'), 'indexes' => $index, 'searches' => $seen];`,
        {},
        900_000,
      );
      must(search.engineClass === "search_simpledb\\engine", `the engine is ${search.engineClass}`);
      must(search.rowsInIndex > 0, "nothing was indexed");
      const exact = search.searches[0];
      must(exact.titles.includes("Fotosíntesis"), `the search for "${exact.q}" finds ${JSON.stringify(exact.titles)}${exact.error ? ` — ${exact.error.message}` : ""}`);
      const page = await t.visit(`/search/index.php?q=${encodeURIComponent("fotosíntesis")}`);
      must(!page.failure, `the search page: ${page.failure}`);
      must(/Fotosíntesis/.test(page.text), "the search page does not show the result");
      await keep(["SELECT COUNT(*) FROM {search_simpledb_index}"]);
      // The same, as the page shows it, and with what each server's full-text index treats in
      // its own way: a prefix, a phrase, a word left out, a word of three letters or less.
      const shown = {};
      for (const q of ["fotosíntesis", "fotosintesis", "FOTOSINTESIS", "cloroplastos", "luz energía", "ausente", "foto*", "\"energía química\"", "luz -química", "+luz +ausente", "la", "luz", "what luz", "the fotosíntesis", "how", "l'energía"]) {
        const one = await t.visit(`/search/index.php?q=${encodeURIComponent(q)}`);
        shown[q] = one.failure ? { failure: one.failure.slice(0, 1500) } : await t.frame().evaluate(() => ({ results: [...document.querySelectorAll(".result .result-title, .search-results .result h4")].map((e) => e.textContent.replace(/\s+/g, " ").trim()), says: (document.querySelector(".search-results")?.textContent || "").replace(/\s+/g, " ").trim().slice(0, 400) }));
      }
      const emitsMatch = search.searches.some((s) => s.statements.some((sql) => /MATCH\s*\(.*AGAINST/is.test(sql)));
      // What Moodle asks the server before it writes the search (which words are not indexed),
      // and the text that it then writes into AGAINST for each search above.
      const asked = await t.php(
        `$said = []; foreach (['innodb_ft_min_token_size', 'innodb_ft_enable_stopword', 'innodb_ft_server_stopword_table'] as $name) { try { $said[$name] = $DB->get_field_sql("SELECT @@$name"); } catch (dml_exception $e) { $said[$name] = 'error: ' . $e->error; } }
         $engine = \\core_search\\manager::instance(true)->get_engine(); $write = new ReflectionMethod($engine, 'get_fulltext_query');
         foreach ($args['searches'] as $q) { $said['AGAINST'][$q] = $write->invoke($engine, $q); }
         return $said;`,
        { searches: Object.keys(shown) },
      );
      return { ...search, emitsMatchAgainst: emitsMatch, asked, shown };
    }));

    go = go && (await t.stage("backup and restore", async () => {
      const made = await t.php(
        `require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php'); require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
         $controller = new backup_controller(backup::TYPE_1COURSE, $course->id, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id);
         $controller->execute_plan(); $file = $controller->get_results()['backup_destination']; $controller->destroy();
         $backupid = 'b8restore'; $directory = make_backup_temp_directory($backupid);
         $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $directory);
         $newid = restore_dbops::create_new_course('Álgebra (copia)', 'SMOKE2', $course->category);
         $restore = new restore_controller($backupid, $newid, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id, backup::TARGET_NEW_COURSE);
         if (!$restore->execute_precheck()) { $problems = $restore->get_precheck_results(); if (!empty($problems['errors'])) { throw new RuntimeException('Restore precheck: ' . json_encode($problems['errors'])); } }
         $restore->execute_plan(); $restore->destroy();
         // The decimals as the backup file has them.
         $again = make_backup_temp_directory('b8read'); $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $again);
         $decimals = [];
         foreach (array_merge(["$again/gradebook.xml"], glob("$again/activities/quiz_*/quiz.xml") ?: [], glob("$again/activities/quiz_*/grades.xml") ?: []) as $xml) {
             if (preg_match_all('~<(finalgrade|rawgrade|rawgrademax|grademax|gradepass|multfactor|sumgrades|grade|gradeval|maxmark)>([^<]*)</~', (string) @file_get_contents($xml), $found, PREG_SET_ORDER)) {
                 foreach ($found as [, $tag, $value]) { $decimals[] = basename($xml) . " $tag $value"; }
             }
         }
         fulldelete($again); sort($decimals);
         return ['file' => $file->get_filename(), 'bytes' => $file->get_filesize(), 'course' => (int) $newid, 'decimalsInTheFile' => array_values(array_unique($decimals))];`,
        {},
        1_800_000,
      );
      const [courses, [attempts], [grades]] = await keep([
        "SELECT c.shortname, (SELECT COUNT(*) FROM {course_modules} cm WHERE cm.course = c.id) AS modules, (SELECT COUNT(*) FROM {quiz} q WHERE q.course = c.id) AS quizzes FROM {course} c WHERE c.id > 1 ORDER BY c.id",
        `SELECT COUNT(*) FROM {quiz_attempts} a JOIN {quiz} q ON q.id = a.quiz WHERE q.course = ${made.course} AND a.state = 'finished'`,
        `SELECT COUNT(*) FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid WHERE i.courseid = ${made.course} AND g.finalgrade IS NOT NULL`,
      ]);
      must(courses.length === 2 && Number(courses[0][1]) === Number(courses[1][1]) && Number(courses[1][2]) === 1, `the courses read ${JSON.stringify(courses)}`);
      const page = await t.visit(`/course/view.php?id=${made.course}`);
      must(!page.failure, `the restored course: ${page.failure}`);
      must(/Arithmetic/.test(page.text), "the restored course does not show the quiz");
      return { ...made, courses, restoredFinishedAttempts: Number(attempts[0]), restoredGrades: Number(grades[0]) };
    }));

    go && (await t.stage("persist", async () => {
      const statements = (await probe(t.page, { do: "identity" })).identity.library?.statements;
      // Read again now: later stages changed what the earlier ones saw (another login).
      const before = await t.sql(kept.map((k) => k.sql));
      await storeNow(t.page);
      await t.trace?.read();
      await t.log();
      await reload(t.page, 900_000);
      const after = await t.sql(kept.map((k) => k.sql));
      const changed = kept.map((k, i) => ({ sql: k.sql, before: before[i], after: after[i] })).filter((k) => JSON.stringify(k.before) !== JSON.stringify(k.after));
      must(!changed.length, `the database reads differently after the reload: ${JSON.stringify(changed).slice(0, 1500)}`);
      const page = await t.visit(`/course/view.php?id=${t.course}`);
      must(!page.failure, `the course after the reload: ${page.failure}`);
      return { statementsCompared: kept.length, engineStatementsBeforeReload: statements };
    }));
  } finally {
    await t.close();
  }
}

// ---- the upgrade of a plugin ------------------------------------------------------

async function upgradeFlow(browser, artifacts) {
  const old = inventory.upgradeSources[0];
  const fresh = [...inventory.cohort, ...inventory.manualAdditions].find((r) => r.component === old.component && r.eligible);
  const [type, ...rest] = old.component.split("_");
  const name = rest.join("_");
  const address = `upgrade-${old.component}.zip`;
  const query = (siteName) => `moodle=${options.moodle}&db=mysql&blueprint=${encode(blueprint({ webRoot, probeUrl: artifacts.url("b8probe.php"), siteName, plugins: [{ type, name, url: artifacts.url(address) }] }))}`;

  // What a site that never had the older release looks like, to compare with.
  artifacts.alias.set(address, fresh.download.file);
  const control = await site(browser, "upgrade (fresh install of the new release, for comparison)", query("Bridge fresh install"));
  let freshState = null;
  try {
    (await control.stage("boot", () => control.boot())) && (await control.stage("schema", async () => {
      freshState = await control.state(fresh);
      must(String(freshState.version) === fresh.archive.version, `the fresh site has version ${freshState.version}`);
      return { version: freshState.version };
    }));
  } finally {
    await control.close();
  }

  artifacts.alias.set(address, old.download.file);
  const t = await site(browser, "upgrade", query("Bridge upgrade"));
  t.flow.plugin = { component: old.component, from: `${old.artifactVersion} (${old.artifactRelease})`, to: `${fresh.artifactVersion} (${fresh.artifactRelease})` };
  const checks = [
    "SELECT name FROM {customcert} ORDER BY id",
    "SELECT u.username, i.code FROM {customcert_issues} i JOIN {user} u ON u.id = i.userid ORDER BY u.username",
    "SELECT element, name FROM {customcert_elements} ORDER BY id",
    "SELECT COUNT(*) FROM {customcert_templates}",
    "SELECT COUNT(*) FROM {customcert_pages}",
  ];
  let before = null;
  try {
    let go = await t.stage("boot with the older release", async () => {
      const detail = await t.boot();
      const now = await t.state(old);
      must(String(now.version) === old.archive.version, `the site has version ${now.version}, not ${old.archive.version}`);
      return { ...detail, version: now.version };
    });

    go = go && (await t.stage("data on the older release", async () => {
      const made = await t.php(
        `require_once($CFG->libdir . '/testing/generator/lib.php'); $generator = new testing_data_generator();
         $certificate = $generator->create_module('customcert', ['course' => $course->id, 'name' => 'Diploma de álgebra']);
         $template = $DB->get_record('customcert_templates', ['id' => $certificate->templateid], '*', MUST_EXIST);
         $pageid = $DB->get_field('customcert_pages', 'id', ['templateid' => $template->id], IGNORE_MULTIPLE);
         if (!$pageid) { $pageid = (new \\mod_customcert\\template($template))->add_page(); }
         foreach (['studentname' => 'Nombre', 'date' => 'Fecha', 'text' => 'Texto'] as $element => $label) {
             $DB->insert_record('customcert_elements', (object) ['pageid' => $pageid, 'element' => $element, 'name' => $label, 'data' => $element === 'text' ? 'Enhorabuena, ñandú' : null,
                 'font' => 'freesans', 'fontsize' => 12, 'colour' => '#000000', 'posx' => 10, 'posy' => 10, 'width' => 0, 'refpoint' => 0, 'sequence' => 1, 'timecreated' => time(), 'timemodified' => time()]);
         }
         foreach (['avila', 'nunez'] as $username) { \\mod_customcert\\certificate::issue_certificate($certificate->id, $DB->get_field('user', 'id', ['username' => $username])); }
         return ['cmid' => (int) $certificate->cmid];`,
      );
      t.cmid = made.cmid;
      const page = await t.visit(`/mod/customcert/view.php?id=${made.cmid}`);
      must(!page.failure, `the certificate on the older release: ${page.failure}`);
      before = await t.sql(checks);
      must(before[1].length === 2 && before[2].length === 3, `the data reads ${JSON.stringify(before)}`);
      return { issues: before[1].length, elements: before[2].length };
    }));

    go = go && (await t.stage("newer archive on reload", async () => {
      await storeNow(t.page);
      artifacts.alias.set(address, fresh.download.file);
      await t.trace?.read();
      await t.log();
      await reload(t.page, 900_000);
      const shell = await shellLog(t.page);
      const said = /is newer than the installed version[^.]*\./.exec(shell)?.[0] || null;
      const now = await t.state(old);
      must(String(now.diskVersion) === fresh.archive.version, `the code in the site is version ${now.diskVersion}, not ${fresh.archive.version}`);
      return { hostSaid: said, databaseVersion: now.version, codeVersion: now.diskVersion, needsUpgrade: now.needsUpgrade, alreadyUpgradedByTheHost: String(now.version) === fresh.archive.version };
    }));

    go = go && (await t.stage("upgrade", async () => {
      // What the host tells the user to do: the upgrade from Site administration.
      let how = "Site administration";
      if (String((await t.state(fresh)).version) === fresh.archive.version) how = "the host's install step, on the reload";
      else try {
        let page = await t.visit("/admin/index.php", 600_000);
        must(!page.failure, `Site administration: ${page.failure}`);
        // The plugins check, its confirmation, the upgrade itself and its "Continue".
        for (let i = 0; i < 6 && String((await t.state(fresh)).version) !== fresh.archive.version; i++) {
          const button = t.frame().locator('button:has-text("Upgrade Moodle database now"), input[value="Upgrade Moodle database now"], .continuebutton button, .singlebutton button[type="submit"], button:has-text("Continue")').first();
          if (!(await button.count())) break;
          const moved = t.frame().waitForNavigation({ waitUntil: "load", timeout: 600_000 });
          await button.click();
          await moved;
          page = await t.look();
          must(!page.failure, `the upgrade pages: ${page.failure}`);
        }
        t.flow.lastUpgradePage = { path: page.path.split("?")[0], text: page.text.replace(/\s+/g, " ").slice(0, 400) };
      } catch (error) {
        how = `through the probe, because the pages failed: ${String(error.message).slice(0, 500)}`;
      }
      let now = await t.state(fresh);
      if (String(now.version) !== fresh.archive.version) {
        if (how === "Site administration") how = "through the probe: the pages did not run the upgrade";
        const answer = await probe(t.page, { do: "upgrade" }, 900_000);
        if (!answer.ok) throw new PhpError(answer);
        now = await t.state(fresh);
      }
      must(String(now.version) === fresh.archive.version, `after the upgrade the database says ${now.version}`);
      must(!now.needsUpgrade, "Moodle still says that it needs upgrading");
      const after = await t.sql(checks);
      must(JSON.stringify(after) === JSON.stringify(before), `the data changed in the upgrade:\nbefore ${JSON.stringify(before)}\nafter  ${JSON.stringify(after)}`);
      // The same columns, whatever their order: Moodle adds a column AFTER another, and the
      // bridge puts it at the end of the table (a documented difference). On MySQL the order
      // is that of a fresh install.
      const sorted = (list) => [...(list || [])].sort();
      const different = Object.keys(freshState.columns).filter((table) => JSON.stringify(sorted(freshState.columns[table])) !== JSON.stringify(sorted(now.columns[table])));
      const schema = different.map((table) => ({ table, differences: differences(sorted(freshState.columns[table]), sorted(now.columns[table])) }));
      const reordered = Object.keys(freshState.columns).filter((table) => !different.includes(table) && JSON.stringify(freshState.columns[table]) !== JSON.stringify(now.columns[table]));
      const page = await t.visit(`/mod/customcert/view.php?id=${t.cmid}`);
      must(!page.failure, `the certificate after the upgrade: ${page.failure}`);
      const thin = [how.startsWith("through the probe") ? how : null, schema.length ? "the upgraded tables differ from those of a fresh install of the new release (not compared with MySQL here)" : null].filter(Boolean);
      return { status: thin.length ? "partial" : "pass", reason: thin.join("; ") || undefined, how, version: now.version, columnsDifferentFromAFreshInstall: schema, sameColumnsInAnotherOrder: reordered, rows: now.tables };
    }));

    go && (await t.stage("persist", async () => {
      await storeNow(t.page);
      await t.trace?.read();
      await t.log();
      await reload(t.page, 900_000);
      const now = await t.state(fresh);
      must(String(now.version) === fresh.archive.version, `after the reload the database says ${now.version}`);
      const after = await t.sql(checks);
      must(JSON.stringify(after) === JSON.stringify(before), "the data reads differently after the reload");
      return {};
    }));
  } finally {
    await t.close();
  }
}

const artifacts = await serveArtifacts(options.artifacts);
const { browser, version, rules } = await launch(options.playground, { headless: !options.headed, browser: options.browser });
results.browser = `${options.browser} ${version}`;
results.network = options.browser === "chromium" ? `--host-resolver-rules=${rules}` : "every host but loopback goes to a proxy that is not there";
try {
  if (only.includes("site")) {
    process.stderr.write("site flows\n");
    await siteFlows(browser, artifacts);
  }
  if (only.includes("upgrade")) {
    process.stderr.write("plugin upgrade\n");
    await upgradeFlow(browser, artifacts);
  }
} finally {
  await browser.close();
  artifacts.close();
}
results.finished = new Date().toISOString();
save();
for (const [name, flow] of Object.entries(results.flows)) process.stdout.write(`${name}: ${flow.stages.map((s) => `${s.stage}=${s.status}`).join(" ")}\n`);
// A connection that the browser left open must not keep the process alive.
process.exit(0);
