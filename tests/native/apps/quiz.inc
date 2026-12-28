// Called from the Moodle 5.3 E2E probe, inside the disposable site only.
case 'quiz':
    require_once $CFG->dirroot . '/course/modlib.php';
    require_once $CFG->dirroot . '/mod/quiz/locallib.php';
    require_once $CFG->libdir . '/questionlib.php';
    \core\session\manager::set_user(get_admin());
    $course = $DB->get_record('course', ['shortname' => 'SHIM'], '*', MUST_EXIST);
    $module = add_moduleinfo((object) [
        'course' => $course->id, 'section' => 1, 'visible' => 1,
        'module' => $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST),
        'modulename' => 'quiz', 'name' => 'Arithmetic', 'intro' => 'Sum', 'introformat' => FORMAT_HTML,
        'cmidnumber' => '', 'groupmode' => 0, 'groupingid' => 0,
        'preferredbehaviour' => 'deferredfeedback', 'questionsperpage' => 1, 'shuffleanswers' => 0,
        'navmethod' => 'free', 'grade' => 10, 'sumgrades' => 0, 'grademethod' => QUIZ_GRADEHIGHEST,
        'decimalpoints' => 2, 'questiondecimalpoints' => -1, 'attempts' => 0, 'attemptonlast' => 0,
        'quizpassword' => '', 'subnet' => '', 'browsersecurity' => '', 'delay1' => 0, 'delay2' => 0,
        'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0, 'duedate' => 0,
        'overduehandling' => 'autosubmit', 'graceperiod' => 0,
    ], $course);
    $quiz = $DB->get_record('quiz', ['id' => $module->instance], '*', MUST_EXIST);
    $context = context_module::instance($module->coursemodule);
    $file = get_file_storage()->create_file_from_string([
        'contextid' => $context->id, 'component' => 'mod_quiz', 'filearea' => 'intro',
        'itemid' => 0, 'filepath' => '/', 'filename' => 'sum.txt',
    ], '2 + 3');
    if ($file->get_content() !== '2 + 3') {
        throw new RuntimeException('Unexpected file contents');
    }

    $category = question_get_default_category($context->id, true);
    $empty = ['format' => FORMAT_HTML, 'text' => '', 'itemid' => 0];
    $question = question_bank::get_qtype('truefalse')->save_question((object) ['qtype' => 'truefalse'], (object) [
        'category' => (string) $category->id, 'name' => 'Sum check', 'defaultmark' => 1, 'penalty' => 1,
        'questiontext' => ['format' => FORMAT_HTML, 'text' => '2 + 3 = 5', 'itemid' => 0],
        'generalfeedback' => $empty, 'correctanswer' => 1, 'feedbacktrue' => $empty, 'feedbackfalse' => $empty,
    ]);
    quiz_add_quiz_question($question->id, $quiz, 1);
    $student = $DB->get_record('user', ['username' => 'avila'], '*', MUST_EXIST);
    \core\session\manager::set_user($student);
    $settings = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
    $settings->get_grade_calculator()->recompute_quiz_sumgrades();
    $started = quiz_prepare_and_start_new_attempt($settings, 1, null, false, [], [], $student->id);
    $attempt = \mod_quiz\quiz_attempt::create($started->id);
    $attempt->process_submitted_actions(time(), false, [1 => ['answer' => '1']]);
    $attempt->process_submit(time(), false);
    $attempt->process_grade_submission(time());
    break;
