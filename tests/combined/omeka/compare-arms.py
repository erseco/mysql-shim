"""An arm against B0 and, where it was run, against native MySQL: one outcome for each check.

python3 compare-arms.py <arm results directory> <out.json> [--base results/b0] [--native results/native-mysql]

as before    what was observed is what B0 observed
fixed        not as B0, and as native MySQL, or a check that failed on B0 and passes
regression   not as B0, which was as native MySQL, or a check that passed on B0 and fails
changed      not as B0 and not as MySQL (to be read by a person), or no answer of MySQL
Times, dates, sizes of pages, addresses, keys and random file names are left out.
"""
import collections, json, os, re, sys
here = os.path.dirname(os.path.abspath(__file__))
args = sys.argv[1:]
opt = lambda name, default: args[args.index(name) + 1] if name in args else default
arm_dir, out = args[0], args[1]
base_dir, native_dir = opt('--base', here + '/results/b0'), opt('--native', here + '/results/native-mysql')
VOLATILE = re.compile(r'(?:^|_)(?:ms|reload_ms|elapsed_ms)$|^o:(?:created|modified)$|^bytes$|^rows_total$')
def plain(v):
    if isinstance(v, list): return [plain(x) for x in v]
    if isinstance(v, dict): return {k: plain(x) for k, x in v.items() if not VOLATILE.search(k)}
    if not isinstance(v, str): return v
    v = re.sub(r'https?://127\.0\.0\.1:\d+(?:/playground/[^/]+/[^/]+)?', '<site>', v)
    v = re.sub(r'\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\+00:00)?', '<time>', v)
    v = re.sub(r'key_identity=[^&\s"]+&key_credential=[^&\s"]+', '<key>', v)
    return re.sub(r'\b[0-9a-f]{40}\b', '<file>', v)
# The same answer whatever PHP type a number has.
def loose(v):
    if isinstance(v, list): return [loose(x) for x in v]
    if isinstance(v, dict): return {k: loose(x) for k, x in v.items()}
    if isinstance(v, bool) or v is None: return v
    return str(v)
def read(directory, name):
    path = os.path.join(directory, name)
    return json.load(open(path)) if os.path.exists(path) else None
def failed(check): return [(f.get('sql', '')[:300], str((f.get('error') or {}).get('code'))) for f in check.get('failed_sql') or []]
def outcome(b0, arm, mysql):
    if b0 is None: return 'new'
    ob, oa = plain(b0.get('observed')), plain(arm.get('observed'))
    if ob == oa and b0.get('ok') == arm.get('ok') and sorted({s for s, _ in failed(b0)}) == sorted({s for s, _ in failed(arm)}): return 'as before'
    if b0.get('ok') is True and arm.get('ok') is False: return 'regression'
    if len(failed(arm)) > len(failed(b0)): return 'regression'
    if mysql is not None:
        om = loose(plain(mysql.get('observed')))
        if loose(oa) == om and loose(ob) != om: return 'fixed'
        if loose(ob) == om and loose(oa) != om: return 'regression'
    if b0.get('ok') is False and arm.get('ok') is True: return 'fixed'
    if len(failed(arm)) < len(failed(b0)): return 'fixed'
    if loose(ob) == loose(oa): return 'as before, another PHP type'
    return 'changed'
def sets(directory):
    core, spatial = read(directory, 'core-workflows.json'), read(directory, 'mapping-workflows.json')
    flows, breadth = read(directory, 'site-flows.json'), read(directory, 'module-breadth.json')
    found = {}
    if core: found['core'] = {c['id']: c for c in core['checks']}
    for name, one in (spatial or {}).get('results', {}).items(): found['spatial: ' + name] = {c['id']: c for c in one['checks']}
    for name, one in (flows or {}).get('results', {}).items(): found['site: ' + name] = {c['id']: c for c in one['checks']}
    if breadth:
        found['modules'] = {m['module']: {'observed': {'label': m['classification'], 'stages': m['stages'], 'exercised': m.get('exercised'), 'soft': [[s['kind'], s['what']] for s in m.get('soft_failures') or []], 'hard': [[s['kind'], s['what']] for s in m.get('hard_failures') or []], 'specific': (m.get('specific') or {}).get('observed')},
            'ok': None if m['classification'] in ('skipped', 'incompatible host version') else 'failed' not in m['stages'].values(),
            'failed_sql': m.get('failed_sql'), 'label': m['classification'], 'reason': m['reason']} for m in breadth['modules'] if m['classification'] != 'skipped'}
    return found
b0, arm, mysql = sets(base_dir), sets(arm_dir), sets(native_dir)
result = {}
for name, checks in arm.items():
    rows = []
    for id_, check in checks.items():
        old, server = b0.get(name, {}).get(id_), mysql.get(name, {}).get(id_)
        verdict = outcome(old, check, server)
        row = {'check': id_, 'outcome': verdict, 'as_mysql': None if server is None else loose(plain(check.get('observed'))) == loose(plain(server.get('observed')))}
        if check.get('label'): row['label'] = check['label']; row['b0_label'] = (old or {}).get('label')
        if verdict != 'as before':
            row |= {'b0': plain((old or {}).get('observed')), 'arm': plain(check.get('observed')), 'mysql': plain((server or {}).get('observed')), 'b0_ok': (old or {}).get('ok'), 'ok': check.get('ok'), 'b0_failed_sql': failed(old or {}), 'failed_sql': failed(check)}
        rows.append(row)
    result[name] = {'counts': dict(collections.Counter(r['outcome'] for r in rows)), 'as_mysql': dict(collections.Counter(str(r['as_mysql']) for r in rows)), 'missing': [i for i in b0.get(name, {}) if i not in checks] if name != 'modules' else [], 'rows': rows}
    print(name, result[name]['counts'], 'as mysql', result[name]['as_mysql'], ('missing ' + str(result[name]['missing'])) if result[name]['missing'] else '')
json.dump(result, open(out, 'w'), indent=1, ensure_ascii=False)
short = lambda v: json.dumps(v, ensure_ascii=False)[:int(opt('--cut', '260'))]
if '--show' in args:
    for name, one in result.items():
        for r in one['rows']:
            if r['outcome'] not in ('as before', 'new'): print(f"\n[{r['outcome']}] {name} / {r['check']} ok {r['b0_ok']} -> {r['ok']}\n  b0    {short(r['b0'])}\n  arm   {short(r['arm'])}\n  mysql {short(r['mysql'])}\n  sql   {short(r['b0_failed_sql'])} -> {short(r['failed_sql'])}")
