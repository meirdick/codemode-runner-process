// Differential test of the date parser of harness.js (rule 13.7) against node's Date.parse.
// It takes the code between the <date-parser> markers of src/harness.js, runs it in node, and
// compares it with Date.parse on random texts in the accepted forms. The parser may give
// undefined (the engine then ends the run with unsupported), never another value than node.
//
//   TZ=UTC node engine-rust/tests/date-diff.mjs [count] [seed]
//   TZ=UTC node engine-rust/tests/date-diff.mjs --sample=N [seed]
// --sample prints N texts that the parser takes, with node's values, as JSON (for the engine test).
import { readFileSync } from 'node:fs';

const here = new URL('..', import.meta.url).pathname;
const harness = readFileSync(here + 'src/harness.js', 'utf8');
const part = harness.slice(harness.indexOf('// <date-parser>'), harness.indexOf('// </date-parser>'));
if (part.length < 100) throw new Error('date-diff: no <date-parser> part in harness.js');
const apply = Reflect.apply;
const regexpExec = RegExp.prototype.exec;
const parse = new Function('exec', 'NumberCtor', 'slice', 'floor', `${part}; return parseDateText;`)(
  (re, s) => apply(regexpExec, re, [s]), Number, (s, a, b) => s.slice(a, b), Math.floor,
);
const profile = JSON.parse(readFileSync(here + 'src/profile.json', 'utf8'));
const patterns = Object.values(profile.datePatterns).map((p) => new RegExp(p));

const sample = process.argv[2]?.startsWith('--sample=') ? Number(process.argv[2].slice(9)) : null;
const count = sample === null ? Number(process.argv[2] ?? 3_000_000) : 10_000_000;
let st = Number(process.argv[3] ?? 88172645) >>> 0 || 1;
const rnd = (n) => { st ^= st << 13; st >>>= 0; st ^= st >>> 17; st ^= st << 5; st >>>= 0; return st % n; };
const pick = (a) => a[rnd(a.length)];
const pad = (n, w) => String(n).padStart(w, '0');
const years = () => pick([pad(rnd(10000), 4), pad(rnd(120), 4), pad(1900 + rnd(200), 4), '0000', '9999', '+' + pad(rnd(300000), 6), '-' + pad(rnd(300000), 6), '+275760', '-271821', '+002026', '-000000']);
const two = (max) => pad(rnd(max), 2);
const text = () => {
  const k = rnd(3);
  if (k === 0) {
    let s = years();
    const parts = rnd(3);
    if (parts >= 1) s += '-' + pick([two(14), '01', '12', '02']);
    if (parts >= 2) s += '-' + pick([two(33), '29', '30', '31', '28']);
    if (rnd(3)) {
      s += pick(['T', ' ']) + pick([two(26), '24', '23']) + ':' + pick([two(61), '00', '59']);
      if (rnd(2)) { s += ':' + pick([two(62), '00', '59', '60']); if (rnd(2)) s += '.' + String(rnd(1e9)).slice(0, 1 + rnd(9)); }
      const o = rnd(4);
      if (o === 1) s += 'Z';
      if (o >= 2) s += pick(['+', '-']) + pick([two(26), '00', '23', '24', '99']) + (o === 2 ? ':' : '') + pick([two(61), '00', '59', '60', '99']);
    }
    return s;
  }
  const day = pick(['Mon', 'Tue', 'Sun']);
  const mon = pick(['Jan', 'Feb', 'Mar', 'Apr', 'Nov', 'Dec']);
  const time = pick([two(26), '24', '00']) + ':' + pick([two(61), '00']) + ':' + pick([two(63), '00', '60', '59']);
  if (k === 1) return `${day}, ${pick([two(34), '29', '30', '31', '00'])} ${mon} ${pick([pad(rnd(10000), 4), pad(rnd(120), 4), '2026'])} ${time} ${pick(['GMT', '+' + pad(rnd(10000), 4), '-' + pad(rnd(10000), 4), '+0000'])}`;
  return `${day} ${mon} ${pick([two(34), '29', '30', '31', '00'])} ${pick([pad(rnd(10000), 4), pad(rnd(120), 4), '-' + pad(rnd(10000), 4), pad(rnd(1000000), pick([5, 6])), '275760', '2026'])} ${time} GMT${pick(['+', '-'])}${pick([pad(rnd(10000), 4), '0000', '0100'])}${pick(['', ' (Coordinated Universal Time)', ' (x)'])}`;
};

if (sample !== null) {
  const out = [];
  while (out.length < sample) {
    const s = text();
    if (patterns.some((p) => p.test(s)) && parse(s) !== undefined) out.push([s, Date.parse(s)]);
  }
  // No process.exit() here: it would cut the output to a pipe.
  process.stdout.write(JSON.stringify(out.map(([s, v]) => [s, Number.isNaN(v) ? 'NaN' : v])) + '\n');
} else {
  compareAll();
}

function compareAll() {
let checked = 0;
let differ = 0;
let unsupported = 0;
for (let i = 0; i < count; i++) {
  const s = text();
  if (!patterns.some((p) => p.test(s))) continue;
  checked++;
  const mine = parse(s);
  if (mine === undefined) { unsupported++; continue; }
  const ref = Date.parse(s);
  if (!Object.is(mine, ref)) {
    differ++;
    if (differ <= 20) console.log(JSON.stringify(s), 'harness', mine, 'node', ref);
  }
}
console.log(`date-diff: ${checked} texts, ${differ} differ, ${unsupported} unsupported`);
process.exitCode = differ === 0 ? 0 : 1;
}
