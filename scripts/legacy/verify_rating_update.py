#!/usr/bin/env python3
"""Verify V2 "更新當月評級" against the old system, per analyst and per level.
Inputs (numeric analyst ids only, no names):
  old side : EITHER the r19p probe output file (section [P5] is parsed directly: python3 verify_rating_update.py probe-r19p-output.txt v2.json)
             OR a JSON file shaped like: {"<old_analyst_id>": {"profile_level": 2, "m": {"2026-09": 2, "2026-10": 2, "2026-11": 3, "2026-12": 3}}}
             (from ssm-r19p section [P5]: columns m08..m12 -> months 2026-08..2026-12; NULL -> leave out)
  v2.json  : [{"analyst_id": 5, "month": "2026-11", "score_current": 72, "score_prev": 70,
               "v2_next_level": 3, "v2_base": 2, "v2_prev_level": 2}, ...]
             month = the V2 EVALUATION month M; v2_next_level = V2 next rating, equal to old stored rating of month M+1.
             score_current = V2 current.rating.total_score of M (rounded int like old intval); score_prev = of M-1.
Checks per row:
  A  oracle(old stored base/prev-prev + V2 scores) == v2_next_level   -> V2 algorithm/inputs are the old algorithm
  B  old stored rating(M+1)   == v2_next_level                        -> V2 result equals what the old system saved
  C  v2_base == base the old algorithm would use                       -> same starting level
Exit code 1 if any mismatch. Prints counts per level and the mismatching rows (ids and numbers only).
"""
import json, sys
from collections import defaultdict

def prev_month(m, n=1):
    y, mo = int(m[:4]), int(m[5:7])
    t = y * 12 + (mo - 1) - n
    return "%04d-%02d" % (t // 12, t % 12 + 1)

def old_rule(base, reset, cur, prev):
    """Verbatim port of AnalystRatingController::calculateMonthlyRating :1224-1311 (level only)."""
    new, terminate = base, 0
    if 0 < cur < 40:
        new, terminate = max(0, base - 1), 1
    elif 0 < cur < 50:
        new = max(0, base - 1)
    elif (not reset) and prev >= 68 and cur >= 68:
        new = min(3, base + 1)
    elif (not reset) and 0 < prev < 60 and 0 < cur < 60:
        new = max(0, base - 1)
    elif cur >= 60:
        new = base
    return new, terminate

def run(old, v2):
    bad, per = [], defaultdict(lambda: [0, 0, 0, 0])  # level -> [rows, A ok, B ok, C ok]
    for r in v2:
        aid, m = str(r["analyst_id"]), r["month"]
        o = old.get(aid)
        if o is None:
            bad.append((aid, m, "NO_OLD_ANALYST")); continue
        om = o.get("m", {})
        base = om.get(m)
        if base is None:
            base = o.get("profile_level") or 0       # old getCurrentAnalystRatingLevel: missing/NULL -> 0
        pp = om.get(prev_month(m))
        reset = pp is not None and int(pp) != int(base)
        exp, term = old_rule(int(base), reset, int(r["score_current"]), int(r["score_prev"]))
        a = exp == r["v2_next_level"]
        stored = om.get(prev_month(m, -1))
        b = None if stored is None else int(stored) == r["v2_next_level"]
        c = int(base) == r["v2_base"]
        lv = int(base)
        per[lv][0] += 1; per[lv][1] += bool(a); per[lv][2] += (b is not False); per[lv][3] += bool(c)
        if not a: bad.append((aid, m, "A_ALGO exp=%d v2=%s base=%d reset=%d cur=%s prev=%s" % (exp, r["v2_next_level"], base, reset, r["score_current"], r["score_prev"])))
        if b is False: bad.append((aid, m, "B_STORED old_%s=%s v2=%s" % (prev_month(m, -1), stored, r["v2_next_level"])))
        if not c: bad.append((aid, m, "C_BASE old_base=%d v2_base=%s" % (base, r["v2_base"])))
    return per, bad

def parse_r19p(path):
    """Read the old-side input straight from the r19p probe output (section [P5]); NULL cells are left out."""
    lines = open(path, encoding='utf-8').read().split('\n')
    start = next(i for i, l in enumerate(lines) if l.startswith('-- [P5]'))
    head = lines[start + 1].split('\t')
    assert head[:4] == ['id', 'user_type', 'sort_id', 'profile_level'], 'unexpected P5 header: %r' % head
    months = ['2026-%s' % h[1:] for h in head[4:]]          # m08..m12 -> 2026-08..2026-12
    old = {}
    for l in lines[start + 2:]:
        if l.startswith('-- [P') or l.startswith('DONE') or not l.strip(): break
        c = l.split('\t')
        if len(c) != len(head): break
        old[c[0]] = {'profile_level': int(c[3]), 'user_type': int(c[1]),
                     'm': {mo: int(v) for mo, v in zip(months, c[4:]) if v != 'NULL'}}
    return old

def load_old(path):
    if path.endswith('.json'): return json.load(open(path))
    return parse_r19p(path)

def main(argv):
    old = load_old(argv[1]); v2 = json.load(open(argv[2]))
    per, bad = run(old, v2)
    print("level rows A_ok B_ok_or_no_stored C_ok")
    for lv in sorted(per): print(lv, *per[lv])
    print("mismatches", len(bad))
    for x in bad[:60]: print(*x)
    return 1 if bad else 0

if __name__ == "__main__":
    sys.exit(main(sys.argv))
