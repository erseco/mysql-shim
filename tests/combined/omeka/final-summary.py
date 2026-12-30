"""The results of a candidate in one file: results/<arm>/summary.json.

python3 final-summary.py [<arm> <checksum> <commit> [<earlier arm>]]    after the runs; reads results/{b0,native-mysql,<arm>} beside it;
compare-arms.py does the comparison with B0, and with the earlier arm when one is given. The default is the first candidate, final.
"""
import collections, json, os, subprocess, sys, tempfile
here = os.path.dirname(os.path.abspath(__file__)); R = here + '/results/'
ARM, SUM, COMMIT = sys.argv[1:4] if len(sys.argv) > 3 else ('final', '684e2978598da6893ace7935774b8cf6dbbbe1b0d6bffe28ffb86926f7f022c6', 'c4680b0')
EARLIER = sys.argv[4] if len(sys.argv) > 4 else None
def compare(directory, base='b0'):
    with tempfile.NamedTemporaryFile(suffix='.json') as f:
        subprocess.run([sys.executable, here + '/compare-arms.py', R + directory, f.name, '--base', R + base], check=True, capture_output=True)
        return json.load(open(f.name))
# "changed" is for a person to read. Read, and why each one has its outcome:
READ = {
    'core': ('fixed', 'the order follows the relevance of MySQL now (fulltext-relevance.json); rows with the same relevance keep the order of B0'),
    'site: limits': ('fixed', 'a text longer than its column is refused with 1406 and nothing of the request stays, as on MySQL; the id of what was rolled back is given again (documented)'),
    'spatial: Cartography/search/annotations-in-box': ('as before', 'still refused (1305 MBRContains); only the SRID of the stored value is another one'),
    'site: set/tables': ('fixed', 'NUMERIC(32,16) with its scale and geographies with SRID 4326, as on MySQL'),
    'site: set/reopened/tables': ('as before', 'the same rows; only the number of lines of the log table is another one'),
}
out = {'arm': ARM, 'checksum': SUM, 'commit': COMMIT, 'compared_with': 'B0 in Chromium (results/b0) and native MySQL 8.4 (results/native-mysql)', 'browsers': {}}
arms = {'chromium': ARM, 'firefox': ARM + '/firefox', 'webkit': ARM + '/webkit', 'collations (Chromium)': ARM + '/collations'}
seen = {}
for name, directory in arms.items():
    if not os.path.isdir(R + directory): continue
    one, not_as_before, counts, groups = compare(directory), [], collections.Counter(), {}
    seen[name] = one
    for group, data in one.items():
        c = collections.Counter()
        for row in data['rows']:
            verdict, why = row['outcome'].split(',')[0], None
            if verdict == 'changed':
                verdict, why = READ.get(f"{group}/{row['check']}") or READ.get(group) or ('changed', 'not read')
            # Better than B0 and still not all: functions or statements that the library does not have.
            if verdict == 'fixed' and (row['check'] == 'functions/each' or row['check'] == 'DataTypeGeometry'): verdict, why = 'better, not whole', 'some of the spatial functions answer now, others are still refused (1305)'
            if group == 'modules' and row.get('label') == 'incompatible host version': verdict = 'not run'
            c[verdict] += 1
            if verdict not in ('as before', 'not run'): not_as_before.append({'group': group, 'check': row['check'], 'outcome': verdict, 'as_mysql': row['as_mysql'], 'why': why, 'label': row.get('label'), 'b0_label': row.get('b0_label')})
        groups[group] = dict(c); counts += c
    out['browsers'][name] = {'counts': dict(counts), 'groups': groups, 'not_as_before': not_as_before}
out['identity'] = [{k: r.get(k) for k in ('browser', 'version', 'ok', 'installed_sha256', 'php', 'sqlite')} for r in json.load(open(here + '/../../evidence/omeka/' + ARM + '/runtime-proof.json'))]
out['host_suites'] = {'unit': '895 of 895', 'specs': ['mysql-shim', 'database', 'legacy-database'], 'as_they_are': {b: {'passed': 5, 'failed': 2} for b in ('chromium', 'firefox', 'webkit')},
    'failed': ['mysql-shim.spec.mjs:47 (SELECT 5.5 % 2 is "1.5" now)', 'legacy-database.spec.mjs:109 (a DECIMAL(10, 2) is "2.50" now)'], 'why': 'expected values written for the old PHP type; MySQL 8.4 gives what the candidate gives',
    'with_the_two_expected_values_changed_in_the_copy': {b: {'passed': 7, 'failed': 0} for b in ('chromium', 'firefox', 'webkit')},
    'other_specs (not run on B0)': {b: {'passed': 31, 'failed': 1} for b in ('chromium', 'firefox', 'webkit')}, 'other_specs_failed': 'shell.spec.mjs:71, the blueprint editor: its script comes from a public CDN, which the guard of these runs refuses; the same test fails on B0 with the guard'}
out['not_run'] = ['timing', '7 modules without a release for Omeka S 4.3.0', 'the modules outside the depth list in Firefox and WebKit', 'the collations in Firefox and WebKit, and unique keys with accents in the application']
# The first candidate also ran the database specs as the host has them; a later one, only with the two values changed.
if ARM != 'final':
    for key in ('as_they_are', 'failed', 'why'): del out['host_suites'][key]
    out['not_run'][3] = 'the collations in Firefox and WebKit, and the spatial, site and module flows with them (the first candidate ran those)'
# Check by check with the earlier candidate: every check should be "as before".
if EARLIER:
    out['against_' + EARLIER] = {}
    for name, directory in arms.items():
        if not os.path.isdir(R + directory) or not os.path.isdir(R + directory.replace(ARM, EARLIER, 1)): continue
        one = compare(directory, directory.replace(ARM, EARLIER, 1))
        out['against_' + EARLIER][name] = {'counts': dict(sum((collections.Counter(g['counts']) for g in one.values()), collections.Counter())), 'missing': {g: d['missing'] for g, d in one.items() if d['missing']},
            'different': [{'group': g, **{k: r.get(k) for k in ('check', 'outcome', 'b0', 'arm')}} for g, d in one.items() for r in d['rows'] if r['outcome'] != 'as before']}
b = json.load(open(R + ARM + '/module-breadth.json'))
out['modules'] = {'denominator': b['denominator'], 'counts': b['counts'], 'b0_counts': json.load(open(R + 'b0/module-breadth.json'))['counts'],
    'not_verified_pass': [{k: m.get(k) for k in ('module', 'version', 'rank', 'classification', 'reason')} for m in b['modules'] if m['classification'] != 'verified pass']}
for name in ('minimized-lines.json', 'fulltext-relevance.json'):
    d = json.load(open(R + ARM + '/' + name)); out[name[:-5]] = d.get('counts') or {k: sum(bool(r[k]) for r in d['searches']) for k in ('same_rows_final', 'same_relevance_final', 'same_rows_b0', 'same_relevance_b0')} | {'searches': len(d['searches'])}
# What the collations change: each check whose answer is not that of arm 1.
if os.path.exists(R + ARM + '/collations/core-workflows.json'):
    path = lambda d, f: json.load(open(f'{R}{d}/{f}')) if os.path.exists(f'{R}{d}/{f}') else None
    a, c, m = path(ARM, 'core-workflows.json'), path(ARM + '/collations', 'core-workflows.json'), path('native-mysql', 'core-workflows.json')
    A, M = ({x['id']: x for x in d['checks']} for d in (a, m))
    t = lambda x: (x.get('observed') or {}).get('titles') if isinstance(x.get('observed'), dict) else None
    changed = [x['id'] for x in c['checks'] if t(x) != t(A[x['id']])]
    out['collations_against_arm_1'] = {'core_differ_from_expectation': {'arm 1': len(a['summary']['differ_from_expectation']), 'collations': c['summary']['differ_from_expectation']}, 'core_failed': c['summary']['failed'],
        'core_changed': [{'check': i, 'arm 1 as mysql': t(A[i]) == t(M[i]), 'collations as mysql': t(next(x for x in c['checks'] if x['id'] == i)) == t(M[i])} for i in changed]}
json.dump(out, open(R + ARM + '/summary.json', 'w'), indent=1, ensure_ascii=False)
for name, one in out.get('against_' + str(EARLIER), {}).items(): print('against', EARLIER, name, one['counts'], one['missing'], json.dumps(one['different'], ensure_ascii=False)[:1500])
for name, one in out['browsers'].items(): print(name, one['counts'], '\n   ', one['groups'])
print(json.dumps({k: v for k, v in out.items() if k in ('minimized-lines', 'fulltext-relevance', 'collations_against_arm_1')}, ensure_ascii=False)[:3000]); print(out['modules']['counts'])
print([ (n, r) for n, o in out['browsers'].items() for r in o['not_as_before'] if r['outcome'] in ('changed', 'regression', 'new')])
