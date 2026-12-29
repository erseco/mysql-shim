// Feed the regular replay tool. Discard setup and the first transactional request.
const emit = (metric, sql) => console.log(JSON.stringify({ request, metric, sql }));
let request = "setup";
emit("schema", "CREATE TABLE t(id INT PRIMARY KEY, label VARCHAR(50), n DECIMAL(12,2), y DOUBLE, other INT)");
emit("seed", "INSERT INTO t VALUES (1, 'item', 0, 0, NULL)");
for (let run = 0; run <= 10; run++) {
  request = "round" + run;
  emit("begin", "BEGIN");
  for (let k = 1; k <= 50; k++) {
    const id = 100 * run + k;
    emit("lookup", "SELECT label FROM t WHERE id=1");
    emit("simple", `INSERT INTO t VALUES (${2*id}, 'niño', 123.45, 0.125, NULL)`);
    emit("complex", `INSERT INTO t VALUES (${2*id+1}, CONCAT('ni', 'ño'), ROUND(-123.456, 2), 1.0 / 8.0, MOD(${id}, 3))`);
  }
  emit("check", "SELECT COUNT(*), SUM(n), SUM(y), SUM(other) FROM t");
  emit("rollback", "ROLLBACK");
}
