<?php

declare(strict_types=1);

use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;
use MysqlShim\Tests\Mysqli\Session;
use MysqlShim\Tests\Mysqlnd\Session as PluginSession;

function verify_lab(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException("Moodle test failed: $test");
    }
}

define('CLI_SCRIPT', true);
$start = hrtime(true);
require $argv[1] . '/config.php';
require_once "$CFG->dirroot/course/lib.php";
require_once "$CFG->dirroot/user/lib.php";
require_once "$CFG->libdir/gradelib.php";
$backend = getenv('LAB_BACKEND');
$phase = $argv[2];
$boot = hrtime(true);
verify_lab(get_class($DB) === ($backend === 'portable' ? 'mysqli_sqlite_moodle_database' : 'mysqli_native_moodle_database'), 'Driver identity');
$admin = authenticate_user_login('admin', getenv('LAB_PASS'));
verify_lab($admin && is_siteadmin($admin), 'Admin authentication');
\core\session\manager::set_user($admin);
$login = hrtime(true);
if ($phase === 'exercise') {
    $record = (object) [
        'username' => 'lab_student', 'email' => 'student@example.invalid', 'confirmed' => 1,
        'firstname' => 'María', 'lastname' => 'Müller', 'auth' => 'manual', 'mnethostid' => $CFG->mnet_localhost_id,
    ];
    $uid = method_exists(\core\user::class, 'create_user')
        ? \core\user::create_user($record, false)
        : user_create_user($record, false);
    $course = create_course((object) [
        'category' => 1, 'shortname' => 'NATIVE', 'fullname' => 'Multilingual lab', 'format' => 'topics',
    ]);
    $role = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    verify_lab(enrol_try_internal_enrol($course->id, $uid, $role), 'Manual enrolment');
    $page = create_module((object) [
        'course' => $course->id, 'name' => 'Résumé', 'section' => 0, 'visible' => 1, 'modulename' => 'page',
        'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
        'content' => '<p>Español Ελληνικά</p>', 'contentformat' => FORMAT_HTML,
        'display' => 0, 'printintro' => 0, 'printlastmodified' => 0,
    ]);
    $context = context_module::instance($page->coursemodule);
    get_file_storage()->create_file_from_string([
        'contextid' => $context->id, 'component' => 'mod_page', 'filearea' => 'content',
        'itemid' => 0, 'filepath' => '/', 'filename' => 'native.txt',
    ], 'Test fixture');
    $item = new grade_item([
        'courseid' => $course->id, 'itemtype' => 'manual', 'itemname' => 'Native lab',
        'gradetype' => GRADE_TYPE_VALUE, 'grademin' => 0, 'grademax' => 100,
    ]);
    verify_lab($item->insert('native-lab') && $item->update_final_grade($uid, 87.5, 'native-lab'), 'Record a grade');

    require_once "$CFG->dirroot/mod/quiz/locallib.php";
    require_once "$CFG->libdir/questionlib.php";
    $module = create_module((object) [
        'course' => $course->id, 'name' => 'Short answers', 'section' => 0, 'visible' => 1, 'modulename' => 'quiz',
        'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
        'quizpassword' => '', 'cmidnumber' => '', 'timeopen' => 0, 'timeclose' => 0, 'duedate' => 0,
        'timelimit' => 0, 'overduehandling' => 'autosubmit', 'graceperiod' => 0, 'attempts' => 0,
        'attemptonlast' => 0, 'preferredbehaviour' => 'deferredfeedback', 'questionsperpage' => 1,
        'grade' => 100, 'sumgrades' => 0, 'grademethod' => QUIZ_GRADEHIGHEST,
        'decimalpoints' => 2, 'questiondecimalpoints' => -1, 'shuffleanswers' => 0, 'navmethod' => QUIZ_NAVMETHOD_FREE,
        'subnet' => '', 'browsersecurity' => '', 'delay1' => 0, 'delay2' => 0, 'showuserpicture' => 0, 'showblocks' => 0,
    ]);
    $moduleContext = context_module::instance($module->coursemodule);
    $category = $CFG->branch < 500
        ? question_make_default_categories([$moduleContext])
        : question_get_default_category($moduleContext->id, true);
    $form = (object) [
        'category' => (string) $category->id, 'name' => 'First sum', 'defaultmark' => 1.0, 'usecase' => false,
        'questiontext' => ['text' => 'What is two plus two?', 'format' => FORMAT_HTML],
        'generalfeedback' => ['text' => '', 'format' => FORMAT_HTML],
        'answer' => ['4'], 'fraction' => [1.0], 'feedback' => [['text' => 'Correct', 'format' => FORMAT_HTML]],
        'hint' => [],
    ];
    $question = question_bank::get_qtype('shortanswer')->save_question((object) ['qtype' => 'shortanswer'], $form);
    $quiz = $DB->get_record('quiz', ['id' => $module->instance], '*', MUST_EXIST);
    quiz_add_quiz_question($question->id, $quiz, 1);
    quiz_settings::create((int) $quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    \core\session\manager::set_user(get_complete_user_data('id', $uid));
    $attempt = quiz_prepare_and_start_new_attempt(quiz_settings::create((int) $quiz->id), 1, null);
    $attemptObject = quiz_attempt::create($attempt->id);
    $attemptObject->process_submitted_actions(time(), false, [1 => ['answer' => '4']]);
    if ($CFG->branch < 500) {
        $attemptObject->process_finish(time(), false);
    } else {
        $submitted = time();
        $attemptObject->process_submit($submitted, false);
        $attemptObject->process_grade_submission($submitted);
    }
    \core\session\manager::set_user($admin);
}
$course = $DB->get_record('course', ['shortname' => 'NATIVE'], '*', MUST_EXIST);
$user = $DB->get_record('user', ['username' => 'lab_student'], '*', MUST_EXIST);
verify_lab($user->firstname === 'María' && is_enrolled(context_course::instance($course->id), $user), 'Student persistence');
verify_lab($DB->record_exists('page', ['name' => 'Résumé', 'course' => $course->id]), 'Activity persistence');
verify_lab($DB->record_exists('files', ['filename' => 'native.txt', 'filesize' => 12]), 'File metadata');
verify_lab($DB->record_exists('grade_grades', ['userid' => $user->id, 'finalgrade' => 87.5]), 'Gradebook persistence');
verify_lab($DB->record_exists('question', ['name' => 'First sum']), 'Question bank persistence');
verify_lab($DB->record_exists('quiz_attempts', ['userid' => $user->id, 'state' => 'finished', 'sumgrades' => 1]), 'Completed quiz');
verify_lab($DB->record_exists('quiz_grades', ['userid' => $user->id, 'grade' => 100]), 'Quiz grade');
verify_lab($DB->record_exists_select('user', $DB->sql_like('lastname', '?'), ['Müll%']), 'Unicode LIKE');
$stats = null;
if ($backend !== 'portable') {
    $session = $backend === 'mysqlnd' ? PluginSession::class : Session::class;
    $stats = $session::$last->get()->engine->stats();
    verify_lab($stats['direct'] > 0 && $stats['translated'] > 0, 'SQL routes');
}
echo json_encode([
    'backend' => $backend, 'phase' => $phase, 'php' => PHP_VERSION,
    'driver' => get_class($DB), 'tables' => count($DB->get_tables()), 'routes' => $stats,
    'boot_ms' => ($boot - $start) / 1e6, 'admin_auth_ms' => ($login - $boot) / 1e6,
    'total_ms' => (hrtime(true) - $start) / 1e6, 'peak_php_bytes' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR), "\n";
