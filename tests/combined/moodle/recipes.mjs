// What "a meaningful operation" is for each plugin of the run: by type first, and by
// plugin where the type is not enough. A recipe is a set of stage functions that get a
// toolkit `t`:
//
//   t.row            the plugin's entry of plugins.json      t.name   its name without the type
//   t.page           the Playwright page of the shell        t.course the id of the course SMOKE
//   t.visit(path)    opens a path in Moodle's frame and returns {path, text, failure, notices}
//   t.frame()        Moodle's frame, to fill forms
//   t.php(code, args) runs PHP in the site through probe.php and returns its result;
//                    a PHP exception becomes a JavaScript one that keeps the SQL
//   t.sql(list)      runs SELECT statements through Moodle's connection
//   t.memo           what an earlier stage wants a later one to know
//
// A stage returns {status, ...detail}; "pass" when it does not say. `external` names the
// outside service without which the plugin's real work cannot be seen here, and `check`
// lists statements whose answers must be the same before and after the page is reloaded.

const must = (condition, message) => {
  if (!condition) throw new Error(message);
};
const clean = (look, what) => must(!look.failure, `${what} shows an error: ${look.failure}`);

// Test-only data generators that Moodle ships outside its tests/ folders, and each plugin
// inside its own. The plugin's author keeps them in step with the plugin.
const GENERATOR = `require_once($CFG->libdir . '/testing/generator/lib.php'); $generator = new testing_data_generator();`;

// ---- activity modules -------------------------------------------------------------

const mod = {
  // The real form of the course page first; the plugin's own generator when the form
  // wants fields that only the plugin knows.
  async operate(t, extra = {}) {
    const title = `Smoke ${t.name}`;
    let how = "form";
    const form = await t.visit(`/course/modedit.php?add=${t.name}&course=${t.course}&section=1&return=0`);
    clean(form, "The form of a new activity");
    const frame = t.frame();
    let created = false;
    if (await frame.locator("#id_name").count()) {
      await frame.locator("#id_name").fill(title);
      const moved = frame.waitForNavigation({ waitUntil: "load", timeout: 90_000 }).then(() => true, () => false);
      await frame.locator("#id_submitbutton").click();
      created = (await moved) && !/modedit\.php/.test(t.frame().url());
    }
    let invalid = [];
    if (!created) {
      invalid = await t.frame().locator(".invalid-feedback:visible, .form-control-feedback:visible").allInnerTexts().catch(() => []);
      how = "generator";
      await t.php(`${GENERATOR} $m = $generator->create_module($args['name'], ['course' => $course->id, 'name' => $args['title']] + $args['extra']); return $m->cmid;`, { name: t.name, title, extra });
    }
    const [[row]] = await t.sql([`SELECT cm.id, cm.instance FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module WHERE m.name = '${t.name}' AND cm.course = ${t.course} ORDER BY cm.id DESC`]);
    must(row, "No course module was stored");
    Object.assign(t.memo, { cmid: Number(row[0]), instance: Number(row[1]), title });
    const view = await t.visit(`/mod/${t.name}/view.php?id=${t.memo.cmid}`);
    clean(view, "The activity");
    return { how, formWanted: invalid.filter(Boolean).slice(0, 5), cmid: t.memo.cmid, viewed: view.path, notices: view.notices };
  },
  async list(t) {
    let page = await t.visit(`/mod/${t.name}/index.php?id=${t.course}`);
    if (page.failure || !page.text.includes(t.memo.title)) {
      const index = page.failure;
      page = await t.visit(`/course/view.php?id=${t.course}`);
      clean(page, "The course page");
      must(page.text.includes(t.memo.title), "The course page does not list the activity");
      return { listed: "course page", indexPage: index ? `error: ${index.slice(0, 300)}` : "does not name the activity" };
    }
    return { listed: page.path };
  },
  async update(t) {
    const title = `Renamed ${t.name}`;
    clean(await t.visit(`/course/modedit.php?update=${t.memo.cmid}&return=1`), "The form of the activity");
    await t.frame().locator("#id_name").fill(title);
    let why = "";
    const moved = t.frame().waitForNavigation({ waitUntil: "load", timeout: 45_000 }).then(() => true, (error) => ((why = String(error.message).split("\n")[0].slice(0, 200)), false));
    await t.frame().locator("#id_submitbutton2, #id_submitbutton").first().click();
    if (!(await moved)) {
      // The browser kept the form: the plugin's own checks in the page want something more.
      const wanted = await t.frame().locator(".invalid-feedback:visible, .form-control-feedback:visible, .alert-danger:visible").allInnerTexts().catch(() => []);
      return { status: "partial", reason: `the form of the activity did not submit in the browser, so the change was not made (the page says: ${JSON.stringify(wanted.filter(Boolean).slice(0, 4))}; the browser: ${why})` };
    }
    const [[row]] = await t.sql([`SELECT name FROM {${t.name}} WHERE id = ${t.memo.instance}`]);
    must(row?.[0] === title, `The name is still "${row?.[0]}"`);
    t.memo.title = title;
    return { name: title };
  },
  check: (t) => [`SELECT id, name FROM {${t.name}} ORDER BY id`, `SELECT COUNT(*) FROM {course_modules} WHERE course = ${t.course}`],
  async after(t) {
    clean(await t.visit(`/mod/${t.name}/view.php?id=${t.memo.cmid}`), "The activity after the reload");
  },
};

// ---- blocks -----------------------------------------------------------------------

const block = {
  async operate(t) {
    await t.php(
      `$page = new moodle_page(); $page->set_course($course); $page->set_pagelayout('course');
       $page->set_pagetype('course-view-' . $course->format); $page->set_url('/course/view.php', ['id' => $course->id]);
       $page->blocks->add_region('side-pre', false);
       $page->blocks->add_block($args['name'], 'side-pre', 0, false, 'course-view-*'); return true;`,
      { name: t.name },
    );
    const page = await t.visit(`/course/view.php?id=${t.course}`);
    clean(page, "The course page with the block");
    const shown = await t.frame().locator(`.block_${t.name}`).count();
    must(shown > 0, "The course page does not render the block");
    return { rendered: shown, notices: page.notices };
  },
  list: async () => ({ status: "n/a", reason: "a block has no list of its own; the course page is its list" }),
  async update(t) {
    await t.php(
      `$record = $DB->get_record('block_instances', ['blockname' => $args['name']], '*', MUST_EXIST);
       block_instance($args['name'], $record)->instance_config_save((object) ['title' => 'Renamed block']); return true;`,
      { name: t.name },
    );
    clean(await t.visit(`/course/view.php?id=${t.course}`), "The course page after the change");
    return {};
  },
  check: (t) => [`SELECT blockname, pagetypepattern, configdata FROM {block_instances} WHERE blockname = '${t.name}'`],
};

// ---- question types ---------------------------------------------------------------

const QUESTION_BANK = `$bank = \\core_question\\local\\bank\\question_bank_helper::get_default_open_instance_system_type($course, true);
  $context = context_module::instance($bank->id); $category = question_get_default_category($context->id, true);`;

// Moodle's file of sample questions (test_question_maker) also declares test cases, and
// the bundle has no PHPUnit: an empty base class lets the file load. Only the sample data
// of the plugin is used from it; nothing of the database is replaced.
const TEST_HELPERS = `spl_autoload_register(function ($class) { if (strpos($class, 'PHPUnit\\\\') === 0) { $cut = strrpos($class, '\\\\'); eval('namespace ' . substr($class, 0, $cut) . '; abstract class ' . substr($class, $cut + 1) . ' {}'); } });
  require_once($CFG->dirroot . '/question/engine/tests/helpers.php');`;

const qtype = {
  // The form of a new question: it reads the plugin's own tables and settings.
  async operate(t) {
    const bank = await t.php(`require_once($CFG->libdir . '/questionlib.php'); ${QUESTION_BANK} return ['cmid' => $bank->id, 'category' => $category->id . ',' . $context->id];`);
    Object.assign(t.memo, bank);
    const form = await t.visit(`/question/bank/editquestion/question.php?cmid=${bank.cmid}&qtype=${t.name}&category=${encodeURIComponent(bank.category)}&returnurl=%2F`);
    clean(form, "The form of a new question");
    must(await t.frame().locator("#id_name").count(), "The form of a new question did not render");
    return { status: "partial", reason: "only the form of a new question: saving and attempting one needs the outside service", notices: form.notices };
  },
  list: async (t) => {
    clean(await t.visit(`/question/edit.php?cmid=${t.memo.cmid}`), "The question bank");
    return {};
  },
  update: async () => ({ status: "n/a", reason: "no question was saved" }),
};

// ---- enrolment --------------------------------------------------------------------

const enrol = {
  async operate(t, fields = {}) {
    const made = await t.php(
      `require_once($CFG->dirroot . '/user/lib.php');
       $plugin = enrol_get_plugin($args['name']);
       $id = $plugin->add_instance($course, $args['fields']);
       $instance = $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
       $userid = user_create_user((object) ['username' => 'pena', 'firstname' => 'Íñigo', 'lastname' => 'Peña', 'email' => 'pena@example.com', 'password' => 'Student1234!', 'mnethostid' => $CFG->mnet_localhost_id, 'confirmed' => 1], false, false);
       $plugin->enrol_user($instance, $userid, $DB->get_field('role', 'id', ['shortname' => 'student']));
       return ['instance' => $id, 'user' => $userid];`,
      { name: t.name, fields },
    );
    Object.assign(t.memo, made);
    const [[row]] = await t.sql([`SELECT COUNT(*) FROM {user_enrolments} WHERE enrolid = ${made.instance} AND userid = ${made.user}`]);
    must(Number(row[0]) === 1, "The user is not enrolled through the new instance");
    return made;
  },
  async list(t) {
    clean(await t.visit(`/enrol/instances.php?id=${t.course}`), "The enrolment methods of the course");
    const people = await t.visit(`/user/index.php?id=${t.course}`);
    clean(people, "The participants of the course");
    must(people.text.includes("Íñigo"), "The participants do not list the enrolled user");
    return {};
  },
  async update(t) {
    await t.php(`$instance = $DB->get_record('enrol', ['id' => $args['id']], '*', MUST_EXIST); enrol_get_plugin($args['name'])->update_status($instance, ENROL_INSTANCE_DISABLED); return true;`, { name: t.name, id: t.memo.instance });
    const [[row]] = await t.sql([`SELECT status FROM {enrol} WHERE id = ${t.memo.instance}`]);
    must(Number(row[0]) === 1, "The instance is not disabled");
    return {};
  },
  check: (t) => [`SELECT enrol, status FROM {enrol} WHERE courseid = ${t.course} ORDER BY id`, `SELECT COUNT(*) FROM {user_enrolments} WHERE enrolid = ${t.memo.instance}`],
};

// ---- themes -----------------------------------------------------------------------

const theme = {
  // The theme is already the site's. Its pages render and its stylesheet compiles.
  async operate(t) {
    const home = await t.visit("/my/");
    clean(home, "The dashboard with the theme");
    const active = await t.frame().evaluate(() => globalThis.M?.cfg?.theme);
    must(active === t.name, `The page uses the theme "${active}"`);
    const started = Date.now();
    const css = await t.frame().evaluate(async () => {
      const link = [...document.querySelectorAll('link[rel="stylesheet"]')].find((l) => /\/theme\/styles\.php/.test(l.href));
      if (!link) return { missing: true };
      const response = await fetch(link.href, { cache: "no-store" });
      return { status: response.status, bytes: (await response.text()).length };
    });
    must(css.status === 200 && css.bytes > 10_000, `The stylesheet did not compile: ${JSON.stringify(css)}`);
    clean(await t.visit(`/course/view.php?id=${t.course}`), "The course page with the theme");
    return { stylesheetBytes: css.bytes, stylesheetSeconds: Math.round((Date.now() - started) / 1000), notices: home.notices };
  },
  list: async (t) => {
    const page = await t.visit("/admin/themeselector.php");
    clean(page, "The theme selector");
    return {};
  },
  async update(t) {
    await t.php(`set_config('brandcolor', '#8a1c7c', 'theme_' . $args['name']); theme_reset_all_caches(); return true;`, { name: t.name });
    clean(await t.visit("/my/"), "The dashboard after the change");
    return {};
  },
  check: (t) => [`SELECT value FROM {config} WHERE name = 'theme'`, `SELECT value FROM {config_plugins} WHERE plugin = 'theme_${t.name}' AND name = 'brandcolor'`],
  before: async (t) => t.php(`set_config('theme', 'boost'); theme_reset_all_caches(); return true;`),
};

// ---- plugins of Site administration (tools, reports, authentication, filters, …) ---

const STUDENT = `$student = $DB->get_record('user', ['username' => 'avila'], '*', MUST_EXIST); \\core\\session\\manager::set_user($student);`;

const admin = {
  // What these plugins share is a page of settings. Opening it is not the plugin's work,
  // so the stage says "partial" unless the plugin's own recipe does more.
  async operate(t) {
    const path = await t.php(`$info = core_plugin_manager::instance()->get_plugin_info($args['component']); $url = $info ? $info->get_settings_url() : null; return $url ? $url->out_as_local_url(false) : null;`, { component: t.row.component });
    if (!path) return { status: "partial", reason: "the plugin has no settings page, and no operation of its own is written" };
    t.memo.settings = path;
    const page = await t.visit(path);
    clean(page, "The plugin's settings");
    return { status: "partial", reason: "only its settings page was opened: no operation of its own is written", settings: path, notices: page.notices };
  },
  async list(t) {
    const page = await t.visit("/admin/plugins.php");
    clean(page, "The plugins overview");
    return { namesThePlugin: page.text.includes(t.row.component) };
  },
  // The settings form, saved as it is: every setting is read, validated and written back.
  async update(t) {
    if (!t.memo.settings) t.memo.settings = await t.php(`$info = core_plugin_manager::instance()->get_plugin_info($args['component']); $url = $info ? $info->get_settings_url() : null; return $url ? $url->out_as_local_url(false) : null;`, { component: t.row.component });
    if (!t.memo.settings) return { status: "n/a", reason: "the plugin has no settings page" };
    clean(await t.visit(t.memo.settings), "The plugin's settings");
    const save = t.frame().locator('form#adminsettings [type="submit"]').first();
    if (!(await save.count())) return { status: "n/a", reason: "the settings page has no form to save" };
    const moved = t.frame().waitForNavigation({ waitUntil: "load", timeout: 120_000 }).then(() => true, () => false);
    await save.click();
    must(await moved, "The settings form did not submit");
    clean(await t.look(), "Saving the settings");
    return {};
  },
  check: (t) => [`SELECT COUNT(*) FROM {config_plugins} WHERE plugin = '${t.row.component}'`],
};

// A type whose plugins have nothing in common to do: the recipe of each one says it.
const none = {
  operate: async () => ({ status: "skipped", reason: "no operation is written for this plugin" }),
  list: async () => ({ status: "skipped", reason: "no operation is written for this plugin" }),
  update: async () => ({ status: "skipped", reason: "no operation is written for this plugin" }),
};

export const byType = { mod, block, qtype, enrol, theme, auth: admin, tool: admin, local: admin, report: admin, filter: admin, logstore: admin };

// ---- plugins ----------------------------------------------------------------------

export const byPlugin = {
  // Needs the plugin's own generator: the form wants at least two groups picked.
  mod_choicegroup: {
    async operate(t) {
      const groups = await t.php(`require_once($CFG->dirroot . '/group/lib.php'); $ids = []; foreach (['Mañana', 'Tarde'] as $name) { $ids[] = groups_create_group((object) ['courseid' => $course->id, 'name' => $name]); } return $ids;`);
      return mod.operate(t, { opt: groups });
    },
  },

  // The activity needs a certificate template of tool_certificate.
  mod_coursecertificate: {
    async operate(t) {
      const template = await t.php(`$template = \\tool_certificate\\template::create((object) ['name' => 'Diploma', 'contextid' => context_system::instance()->id]); return $template->get_id();`);
      return mod.operate(t, { template });
    },
    check: (t) => [...mod.check(t), "SELECT name FROM {tool_certificate_templates} ORDER BY id"],
  },

  mod_zoom: { external: "Zoom API account" },
  mod_jitsi: { external: "Jitsi Meet server" },
  mod_turnitintooltwo: { external: "Turnitin account" },
  mod_vpl: { external: "VPL execution server (only to run submissions)" },

  qtype_coderunner: { external: "Jobe sandbox server" },
  qtype_stack: { external: "Maxima computer algebra system" },
  qtype_aitext: { external: "AI provider" },

  // A question type that needs nothing outside: a question is saved through the plugin's
  // own form data, attempted with the right answer, graded, and changed into version 2.
  qtype_formulas: {
    files: ["question/engine/tests/helpers.php"],
    async operate(t) {
      const made = await t.php(
        `require_once($CFG->libdir . '/questionlib.php'); ${TEST_HELPERS}
         ${QUESTION_BANK}
         $form = test_question_maker::get_question_form_data('formulas', 'testsinglenum');
         $form->category = $category->id . ',' . $context->id;
         $question = question_bank::get_qtype('formulas')->save_question((object) ['qtype' => 'formulas', 'category' => $category->id, 'createdby' => $USER->id], $form);
         $loaded = question_bank::load_question($question->id);
         $usage = question_engine::make_questions_usage_by_activity('core_question_preview', context_system::instance());
         $usage->set_preferred_behaviour('deferredfeedback');
         $slot = $usage->add_question($loaded, 1);
         $usage->start_question($slot);
         $usage->process_action($slot, $loaded->get_correct_response());
         $usage->finish_all_questions();
         question_engine::save_questions_usage_by_activity($usage);
         return ['question' => (int) $question->id, 'usage' => (int) $usage->get_id(), 'cmid' => (int) $bank->id, 'name' => $question->name,
                 'fraction' => $usage->get_question_fraction($slot), 'state' => (string) $usage->get_question_state($slot)];`,
      );
      Object.assign(t.memo, made);
      must(Number(made.fraction) === 1, `The right answer was graded ${made.fraction} (${made.state})`);
      const preview = await t.visit(`/question/bank/previewquestion/preview.php?id=${made.question}&cmid=${made.cmid}`);
      clean(preview, "The preview of the question");
      must(await t.frame().locator(".que.formulas").count(), "The preview does not render the question");
      return { ...made, notices: preview.notices };
    },
    async list(t) {
      const bank = await t.visit(`/question/edit.php?cmid=${t.memo.cmid}`);
      clean(bank, "The question bank");
      must(bank.text.includes(t.memo.name), "The question bank does not list the question");
      return {};
    },
    async update(t) {
      const versions = await t.php(
        `require_once($CFG->libdir . '/questionlib.php'); ${TEST_HELPERS}
         $old = question_bank::load_question_data($args['id']);
         $form = test_question_maker::get_question_form_data('formulas', 'testsinglenum');
         $form->name = 'Renamed formulas'; $form->category = $old->category . ',' . $old->contextid; $form->id = $old->id;
         question_bank::get_qtype('formulas')->save_question($old, $form);
         return $DB->get_fieldset_sql('SELECT v.version FROM {question_versions} v WHERE v.questionbankentryid = ? ORDER BY v.version', [$old->questionbankentryid]);`,
        { id: t.memo.question },
      );
      must(versions.length === 2, `The question has the versions ${JSON.stringify(versions)}`);
      return { versions };
    },
    check: () => [
      "SELECT q.name, q.qtype, v.version FROM {question} q JOIN {question_versions} v ON v.questionid = q.id WHERE q.qtype = 'formulas' ORDER BY v.version",
      "SELECT COUNT(*) FROM {question_attempt_steps}",
      "SELECT COUNT(*) FROM {qtype_formulas_answers}",
    ],
  },

  // The size of every course, added up from the files table, by the plugin's own task
  // and shown by its report.
  report_coursesize: {
    async operate(t) {
      const out = await t.php(
        `get_file_storage()->create_file_from_string(['contextid' => context_course::instance($course->id)->id, 'component' => 'course', 'filearea' => 'overviewfiles', 'itemid' => 0, 'filepath' => '/', 'filename' => 'apuntes.txt'], str_repeat('ñ', 150000));
         set_config('calcmethod', 'cron', 'report_coursesize');
         ob_start(); (new \\report_coursesize\\task\\calculate())->execute(); $said = ob_get_clean();
         require_once($CFG->dirroot . '/report/coursesize/locallib.php');
         return ['said' => trim(strip_tags(substr($said, -400))), 'rows' => $DB->count_records('report_coursesize'),
                 'course' => (int) $DB->get_field('report_coursesize', 'filesize', ['contextlevel' => CONTEXT_COURSE, 'instanceid' => $course->id]),
                 'export' => array_slice((array) report_coursesize_export(0, 'ssize', 'desc'), 0, 3)];`,
      );
      // 150 000 letters of two bytes each.
      must(out.course === 300000, `The course adds up to ${out.course} bytes, not 300000`);
      must(JSON.stringify(out.export).includes("Álgebra y más"), `The plugin's export does not list the course: ${JSON.stringify(out.export)}`);
      const page = await t.visit("/report/coursesize/index.php");
      clean(page, "The report");
      return { ...out, pageNamesTheCourse: /Álgebra y más/.test(page.text), notices: page.notices };
    },
    async list(t) {
      const page = await t.visit("/report/coursesize/index.php?view=users");
      clean(page, "The report by user");
      return {};
    },
    async update(t) {
      const before = await t.sql(["SELECT COUNT(*), COALESCE(SUM(filesize), 0) FROM {report_coursesize}"]);
      const rows = await t.php(
        `get_file_storage()->create_file_from_string(['contextid' => context_course::instance($course->id)->id, 'component' => 'course', 'filearea' => 'overviewfiles', 'itemid' => 0, 'filepath' => '/', 'filename' => 'mas.txt'], str_repeat('a', 70000));
         ob_start(); (new \\report_coursesize\\task\\calculate())->execute(); ob_end_clean();
         return $DB->count_records('report_coursesize');`,
      );
      clean(await t.visit("/report/coursesize/index.php"), "The report after another file");
      const [[course]] = await t.sql([`SELECT filesize FROM {report_coursesize} WHERE contextlevel = 50 AND instanceid = ${t.course}`]);
      must(Number(course[0]) === 370000, `The course adds up to ${course[0]} bytes, not 370000`);
      return { before: before[0][0], rows };
    },
    check: () => ["SELECT COUNT(*) FROM {report_coursesize}", "SELECT COUNT(*) FROM {report_coursesize_users}"],
  },

  // A workflow of the plugin's own samples, fired by a real enrolment and run by its task.
  tool_trigger: {
    async operate(t) {
      const made = await t.php(
        `require_once($CFG->dirroot . '/user/lib.php');
         $json = file_get_contents($CFG->dirroot . '/admin/tool/trigger/sample_workflows/User_enrolment_20180905_0706.json');
         $data = \\tool_trigger\\workflow_process::import_prep($json); $data->workflowactive = 1;
         $id = (new \\tool_trigger\\workflow_process($data))->processform(0, true);
         // As the plugin's own page does after saving a workflow.
         \\cache_helper::purge_by_definition('tool_trigger', 'eventsubscriptions');
         $userid = user_create_user((object) ['username' => 'pena', 'firstname' => 'Íñigo', 'lastname' => 'Peña', 'email' => 'pena@example.com', 'password' => 'Student1234!', 'mnethostid' => $CFG->mnet_localhost_id, 'confirmed' => 1], false, false);
         $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
         enrol_get_plugin('manual')->enrol_user($manual, $userid, $DB->get_field('role', 'id', ['shortname' => 'student']));
         return ['workflow' => (int) $id, 'name' => $data->workflowname];`,
      );
      // The plugin writes the events it saw when the request ends: its task runs in another.
      Object.assign(
        made,
        await t.php(
          `$count = fn($table) => $DB->count_records($table);
           $before = ['events' => $count('tool_trigger_events'), 'queue' => $count('tool_trigger_queue')];
           ob_start(); (new \\tool_trigger\\task\\process_workflows())->execute(); $said = ob_get_clean();
           return $before + ['steps' => $count('tool_trigger_steps'), 'queueAfterTheTask' => $count('tool_trigger_queue'), 'queueRow' => $DB->get_record_sql('SELECT status, tries, laststep FROM {tool_trigger_queue} ORDER BY id', null, IGNORE_MULTIPLE),
                             'ranSteps' => preg_match_all('/Execute workflow step: \\d+/', $said)];`,
        ),
      );
      Object.assign(t.memo, made);
      must(made.workflow > 0 && made.steps > 0, `The workflow was not stored: ${JSON.stringify(made)}`);
      must(made.events > 0, `The enrolment did not reach the workflow: ${JSON.stringify(made)}`);
      must(made.ranSteps === made.steps && Number(made.queueRow?.laststep) === made.steps, `The task did not run the ${made.steps} steps of the workflow: ${JSON.stringify(made)}`);
      return made;
    },
    async list(t) {
      const page = await t.visit("/admin/tool/trigger/manage.php");
      clean(page, "The list of workflows");
      must(page.text.includes(t.memo.name), "The list does not name the workflow");
      return {};
    },
    async update(t) {
      const name = await t.php(
        `$workflow = $DB->get_record('tool_trigger_workflows', ['id' => $args['id']], '*', MUST_EXIST);
         $json = file_get_contents($CFG->dirroot . '/admin/tool/trigger/sample_workflows/User_enrolment_20180905_0706.json');
         $data = \\tool_trigger\\workflow_process::import_prep($json); $data->workflowid = $workflow->id; $data->workflowname = 'Renamed workflow'; $data->workflowactive = 0;
         (new \\tool_trigger\\workflow_process($data))->processform();
         return $DB->get_field('tool_trigger_workflows', 'name', ['id' => $workflow->id]);`,
        { id: t.memo.workflow },
      );
      must(name === "Renamed workflow", `The workflow is still called "${name}"`);
      return {};
    },
    check: () => ["SELECT name, event, enabled FROM {tool_trigger_workflows} ORDER BY id", "SELECT COUNT(*) FROM {tool_trigger_steps}", "SELECT COUNT(*) FROM {tool_trigger_events}", "SELECT status, tries, laststep FROM {tool_trigger_queue} ORDER BY id"],
  },

  // The filter replaces its tags in a text that Moodle formats, and on a page.
  filter_filtercodes: {
    steps: [{ step: "addModule", module: "page", course: "SMOKE", section: 1, name: "Con etiquetas", intro: "", content: "<p>Hola {firstname} {lastname}, estamos en {siteyear}.</p>", contentformat: 1 }],
    async operate(t) {
      const made = await t.php(
        `filter_set_global_state('filtercodes', TEXTFILTER_ON); reset_text_filters_cache(true);
         $cmid = $DB->get_field_sql("SELECT cm.id FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module WHERE m.name = 'page' AND cm.course = ?", [$course->id], MUST_EXIST);
         ${STUDENT}
         return ['cmid' => (int) $cmid, 'text' => format_text('Hola {firstname} {lastname}', FORMAT_HTML, ['context' => context_course::instance($course->id)])];`,
      );
      must(/Hola Ñandú Ávila/.test(made.text), `The filter gave: ${made.text}`);
      const page = await t.visit(`/mod/page/view.php?id=${made.cmid}`);
      clean(page, "The page with the tags");
      must(!page.text.includes("{firstname}") && /Hola \S+/.test(page.text), "The page still shows the tags");
      return { text: made.text };
    },
    async list(t) {
      const page = await t.visit("/admin/filters.php");
      clean(page, "The list of filters");
      return {};
    },
    check: () => ["SELECT filter, active FROM {filter_active} WHERE filter = 'filtercodes'"],
  },

  // A document of the site, uploaded as the settings page does and shown by the plugin.
  local_staticpage: {
    async operate(t) {
      await t.php(
        `get_file_storage()->create_file_from_string(['contextid' => context_system::instance()->id, 'component' => 'local_staticpage', 'filearea' => 'documents', 'itemid' => 0, 'filepath' => '/', 'filename' => 'aviso.html'],
           '<html><head><title>Aviso legal</title></head><body><h1>Aviso legal</h1><p>Texto del aviso, con eñes y acentos: año, también.</p></body></html>');
         return true;`,
      );
      const page = await t.visit("/local/staticpage/view.php?page=aviso");
      clean(page, "The static page");
      must(/Texto del aviso, con eñes y acentos/.test(page.text), "The static page does not show the document");
      return { notices: page.notices };
    },
    async list(t) {
      const page = await t.visit("/local/staticpage/settings_pagelist.php");
      clean(page, "The list of static pages");
      must(/aviso/.test(page.text), "The list does not name the document");
      return {};
    },
    check: () => ["SELECT filename, filesize FROM {files} WHERE component = 'local_staticpage' AND filename <> '.'"],
  },

  // The store keeps the events of a student in its own table until its task sends them.
  logstore_xapi: {
    external: "Learning Record Store (xAPI endpoint)",
    async operate(t) {
      const kept = await t.php(
        `$routes = (string) get_config('logstore_xapi', 'routes');
         // The plugin keeps only the events of this setting; its default is every event it knows.
         if (strpos($routes, 'course_viewed') === false) { set_config('routes', '\\\\core\\\\event\\\\course_viewed', 'logstore_xapi'); }
         set_config('backgroundmode', 1, 'logstore_xapi'); get_log_manager(true);
         ${STUDENT}
         \\core\\event\\course_viewed::create(['context' => context_course::instance($course->id)])->trigger();
         get_log_manager()->dispose(); get_log_manager(true);
         return ['settingHadTheEvent' => strpos($routes, 'course_viewed') !== false, 'own' => $DB->count_records('logstore_xapi_log'), 'standard' => $DB->count_records('logstore_standard_log', ['eventname' => '\\\\core\\\\event\\\\course_viewed', 'userid' => $student->id])];`,
      );
      must(kept.own > 0, `The event is not in the store's table: ${JSON.stringify(kept)}`);
      return { status: "partial", reason: "the event was stored for sending; sending it needs the outside service", ...kept };
    },
    check: () => ["SELECT COUNT(*) FROM {logstore_xapi_log}"],
  },

  auth_saml2: { external: "SAML identity provider" },
  auth_oidc: { external: "OpenID Connect provider (Microsoft Entra ID)" },
  local_o365: { external: "Microsoft 365 tenant" },
  tool_objectfs: { external: "object storage (S3, Azure, Swift)" },
};

export function recipeFor(row) {
  return { ...none, ...(byType[row.type] || {}), ...(byPlugin[row.component] || {}) };
}
