// Uses the existing application fixture and Moodle's public APIs to grade a
// simulated student response. Check persisted rows after journal replay too.
test("a quiz grades a student and stores its question version and attachment", async ({ page }) => {
  await boot(page, "db=mysql&");
  const sql = JSON.stringify([
    "SELECT u.username, a.state, a.sumgrades, g.grade FROM {quiz_attempts} a JOIN {quiz_grades} g ON g.quiz=a.quiz AND g.userid=a.userid JOIN {user} u ON u.id=a.userid",
    "SELECT q.name, q.qtype, v.version FROM {question} q JOIN {question_versions} v ON v.questionid=q.id JOIN {question_bank_entries} e ON e.id=v.questionbankentryid WHERE q.name='Sum check'",
    "SELECT filename, filesize FROM {files} WHERE component='mod_quiz' AND filearea='intro' AND filename='sum.txt'",
  ]);
  const expected = [[["avila", "finished", 1, 10]], [["Sum check", "truefalse", 1]], [["sum.txt", 5]]];
  expect((await probe(page, { do: "quiz", sql })).answers).toEqual(expected);
  await storeNow(page);
  await page.reload({ waitUntil: "commit" });
  await waitForPlaygroundReady(page);
  expect((await probe(page, { sql })).answers).toEqual(expected);
});
