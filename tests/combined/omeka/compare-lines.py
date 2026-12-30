"""How many of the minimized statements each arm answers as MySQL.

python3 compare-lines.py <mysql.json> <out.json> <arm>=<file> ...   (files of native/lines.php)
"""
import collections, json, re, sys
mysql = json.load(open(sys.argv[1])); arms = {a.split('=')[0]: json.load(open(a.split('=')[1])) for a in sys.argv[3:]}
def same(a, b):
    if 'error' in a or 'error' in b:
        return 'error' in a and 'error' in b and int(a['error']['code'] or 0) == int(b['error']['code'] or 0)
    return a.get('rows') == b.get('rows') and a.get('affected') == b.get('affected')
def verdict(server, bridge):
    if same(server, bridge): return 'same'
    if 'error' in bridge: return 'refused by the bridge' if 'error' not in server else 'another error'
    return 'answered differently' if 'error' not in server else 'answered, refused by the server'
short = lambda a: (f"error {a['error']['code']}: {a['error']['message']}" if 'error' in a else json.dumps(a.get('rows', a.get('affected')), ensure_ascii=False))[:400]
rows = []
for i, s in enumerate(mysql['answers']):
    row = {'statement': s['sql'], 'mysql': short(s)}
    for name, arm in arms.items():
        assert arm['answers'][i]['sql'] == s['sql']
        row[name] = short(arm['answers'][i]); row[name + '_against_mysql'] = verdict(s, arm['answers'][i])
    rows.append(row)
counts = {name: dict(collections.Counter(r[name + '_against_mysql'] for r in rows)) for name in arms}
json.dump({'server': mysql['engine'], 'statements': len(rows), 'counts': counts, 'rows': rows}, open(sys.argv[2], 'w'), indent=2, ensure_ascii=False)
print(len(rows), counts)
last = list(arms)[-1] if len(arms) == 1 else 'final'
for r in rows:
    if r.get(last + '_against_mysql') != 'same': print('-', r['statement'][:230], '\n    mysql', r['mysql'][:200], '\n    ', last, r[last][:200])
