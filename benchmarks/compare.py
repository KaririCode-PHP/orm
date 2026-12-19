"""Run from the source checkout with both Composer locks installed."""
import json, subprocess, pathlib, statistics, sys
root = pathlib.Path(__file__).resolve().parent
runs = int(sys.argv[1]) if len(sys.argv) > 1 else 5
if runs < 1:
    raise ValueError('At least one round required')
php = ['php', '-dpcov.enabled=0', '-dopcache.enable_cli=1', '-dopcache.jit=disable']
lanes = [(e, t) for e in ('pdo','kariri','doctrine') for t in ('hydrate','flush','worker')] + [('bulk','flush')]
data = []
for i in range(runs):
    for engine, task in lanes[i % len(lanes):] + lanes[:i % len(lanes)]:
        raw = subprocess.check_output(php + ['run.php',engine,task], cwd=root)
        data.append(json.loads(raw))
summary = []
for e,t in lanes:
    subset = [row for row in data if row['engine']==e and row['task']==t]
    summary.append(dict(engine=e,task=t,**{k: statistics.median(r[k] for r in subset) for k in ('ms','peak','delta')}))
version = subprocess.check_output(php+['-r', '''echo PHP_VERSION, " SQLite ", (new PDO("sqlite::memory:"))->query("SELECT sqlite_version()")->fetchColumn();'''],text=True)
print(json.dumps(dict(runtime=version,rounds=runs,median=summary,samples=data),indent=2))
