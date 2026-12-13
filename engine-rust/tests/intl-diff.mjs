// Compares the Intl subset (src/intl.js) with node 26 for every option set of the data, many
// dates, the seven claimed time zones, numbers and ASCII collation. Any value that differs is a
// failure; `unsupported` is allowed only where the subset says so on purpose.
//
//   TZ=UTC LANG=en_US.UTF-8 node engine-rust/tests/intl-diff.mjs [--quick]
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = new URL('../src/', import.meta.url);
const quick = process.argv.includes('--quick');
class Unsupported extends Error {}
const regexpExec = RegExp.prototype.exec;
const H = {
  apply: Reflect.apply, hasOwn: Object.hasOwn, defineProperty: Object.defineProperty, create: Object.create, isArray: Array.isArray,
  floor: Math.floor, abs: Math.abs, parse: JSON.parse, StringCtor: String, NumberCtor: Number, ObjectCtor: Object, ObjectPrototype: Object.prototype,
  slice: (s, a, b) => s.slice(a, b), charCodeAt: (s, i) => s.charCodeAt(i), fromCharCode: String.fromCharCode, toExponential: (x) => x.toExponential(),
  trim: (s) => s.trim(), test: (re, s) => Reflect.apply(regexpExec, re, [s]) !== null,
  WeakMapCtor: WeakMap, wmGet: (m, k) => m.get(k), wmSet: (m, k, v) => m.set(k, v), TypeErrorCtor: TypeError, RangeErrorCtor: RangeError,
  toStringTag: Symbol.toStringTag, nowMs: 1765411200000,
  unsupported: (text) => { throw new Unsupported(text); },
  utc: (y, m, d) => { const t = new Date(0); t.setUTCFullYear(y, m, d); return t.getTime(); },
  yearOf: (t) => new Date(t).getUTCFullYear(),
  fields: (t) => { const d = new Date(t); return { year: d.getUTCFullYear(), month: d.getUTCMonth(), day: d.getUTCDate(), hour: d.getUTCHours(), minute: d.getUTCMinutes(), second: d.getUTCSeconds(), weekday: d.getUTCDay() }; },
};
const make = vm.runInThisContext(readFileSync(new URL('intl.js', SRC), 'utf8'));
const I = make(H, readFileSync(new URL('intl-data.json', SRC), 'utf8'));
const DATA = JSON.parse(readFileSync(new URL('intl-data.json', SRC), 'utf8'));

let checks = 0;
let fails = 0;
let unsupported = 0;
const unsupportedKinds = new Map();
const fail = (what, mine, node) => {
  fails++;
  if (fails <= 40) console.log(`DIFF ${what}\n  mine ${JSON.stringify(mine)}\n  node ${JSON.stringify(node)}`);
};
const compare = (what, mineFn, nodeFn, allowUnsupported = true) => {
  checks++;
  let mine;
  let node;
  try { mine = { v: mineFn() }; } catch (e) { mine = e instanceof Unsupported ? { u: e.message } : { e: e.constructor.name }; }
  try { node = { v: nodeFn() }; } catch (e) { node = { e: e.constructor.name }; }
  if (mine.u !== undefined) {
    unsupported++;
    unsupportedKinds.set(mine.u, (unsupportedKinds.get(mine.u) ?? 0) + 1);
    if (!allowUnsupported) fail(`${what} (unsupported: ${mine.u})`, mine, node);
    return;
  }
  if (JSON.stringify(mine) !== JSON.stringify(node)) fail(what, mine, node);
};

let st = 2463534242;
const rnd = (n) => { st ^= st << 13; st >>>= 0; st ^= st >>> 17; st ^= st << 5; st >>>= 0; return st % n; };

// Dates: a spread of instants, with edge hours and days.
const instants = [Date.UTC(2026, 10, 29, 13, 5, 9), Date.UTC(2026, 0, 2, 0, 4, 5), Date.UTC(2026, 6, 1, 12, 0, 0), Date.UTC(1999, 11, 31, 23, 59, 59), Date.UTC(2000, 1, 29, 11, 30), Date.UTC(1001, 4, 5, 6, 7, 8), Date.UTC(9999, 11, 31, 23, 59, 59)];
for (let i = 0; i < (quick ? 5 : 40); i++) instants.push(Date.UTC(1950 + rnd(150), rnd(12), 1 + rnd(28), rnd(24), rnd(60), rnd(60)) + rnd(1000));
const LOCALES = ['en-US', 'en-GB', 'en-CA', 'en', 'EN-gb'];
const opt = (k, v) => (v === '-' ? {} : { [k]: v });

// Every field option set of the data, with each hour cycle form.
for (const L of LOCALES) {
  const zones = ['UTC'];
  for (const dk of DATA.dateKeys.concat(['-,-,-,-'])) {
    const [w, y, m, d] = dk.split(',');
    for (const tk of ['-,-,-', ...new Set(DATA.timeKeys.map((k) => k.split(',').slice(0, 3).join(',')))]) {
      const [h, mi, s] = tk.split(',');
      for (const hcOpt of h === '-' ? [{}] : [{}, { hour12: true }, { hour12: false }, { hourCycle: 'h12' }, { hourCycle: 'h23' }]) {
        const o = { ...opt('weekday', w), ...opt('year', y), ...opt('month', m), ...opt('day', d), ...opt('hour', h), ...opt('minute', mi), ...opt('second', s), ...hcOpt, timeZone: zones[0] };
        const t = instants[rnd(instants.length)];
        compare(`DTF ${L} ${JSON.stringify(o)} @${t}`, () => { const f = new I.Intl.DateTimeFormat(L, o); return [f.format(t), f.formatToParts(t)]; },
          () => { const f = new Intl.DateTimeFormat(L, o); return [f.format(t), f.formatToParts(t)]; }, false);
        compare(`DTF resolvedOptions ${L} ${JSON.stringify(o)}`, () => new I.Intl.DateTimeFormat(L, o).resolvedOptions(), () => new Intl.DateTimeFormat(L, o).resolvedOptions());
      }
    }
  }
  for (const ds of ['-', 'full', 'long', 'medium', 'short']) for (const ts of ['-', 'full', 'long', 'medium', 'short']) for (const hcOpt of [{}, { hour12: true }, { hour12: false }, { hourCycle: 'h23' }]) {
    if (ds === '-' && ts === '-') continue;
    const o = { ...opt('dateStyle', ds), ...opt('timeStyle', ts), ...hcOpt };
    for (const t of instants.slice(0, quick ? 3 : 12)) {
      compare(`DTF ${L} ${JSON.stringify(o)} @${t}`, () => { const f = new I.Intl.DateTimeFormat(L, o); return [f.format(t), f.formatToParts(t), f.resolvedOptions()]; },
        () => { const f = new Intl.DateTimeFormat(L, o); return [f.format(t), f.formatToParts(t), f.resolvedOptions()]; });
    }
  }
  // The locale methods of Date, with their own defaults.
  for (const o of [undefined, {}, { weekday: 'long' }, { hour: 'numeric' }, { month: 'short' }, { timeStyle: 'short' }, { dateStyle: 'medium' }, { hour: '2-digit', minute: '2-digit', hour12: true }, { timeZone: 'America/New_York' }]) {
    for (const t of [...instants.slice(0, quick ? 3 : 20), NaN]) {
      for (const m of ['toLocaleString', 'toLocaleDateString', 'toLocaleTimeString']) {
        const mine = { toLocaleString: I.dateToLocaleString, toLocaleDateString: I.dateToLocaleDateString, toLocaleTimeString: I.dateToLocaleTimeString }[m];
        compare(`${m} ${L} ${JSON.stringify(o)} @${t}`, () => mine(t, L, o), () => new Date(t)[m](L, o));
      }
    }
  }
}

// intl-zones-exact: the seven claimed zones, every hour around each change of offset, 2007 to 2099.
const ZONES = ['America/Toronto', 'America/New_York', 'America/Chicago', 'America/Los_Angeles', 'Europe/London', 'Europe/Paris', 'Asia/Tokyo'];
const zoneOpts = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', weekday: 'short' };
for (const zone of ZONES) {
  for (let y = 2007; y <= 2099; y += quick ? 23 : 1) {
    for (const month of [0, 2, 3, 5, 9, 10, 11]) {
      for (let day = 1; day <= 31; day += quick ? 10 : 1) {
        for (const hour of quick ? [1, 7] : [0, 1, 2, 3, 5, 6, 7, 8, 9, 10, 12, 18, 23]) {
          const t = Date.UTC(y, month, day, hour, 30);
          compare(`zone ${zone} @${new Date(t).toISOString()}`, () => new I.Intl.DateTimeFormat('en-US', { ...zoneOpts, timeZone: zone }).format(t),
            () => new Intl.DateTimeFormat('en-US', { ...zoneOpts, timeZone: zone }).format(t), false);
        }
      }
    }
  }
  compare(`zone ${zone} toLocaleString`, () => I.dateToLocaleString(Date.UTC(2026, 6, 1, 12), 'en-US', { timeZone: zone }), () => new Date(Date.UTC(2026, 6, 1, 12)).toLocaleString('en-US', { timeZone: zone }));
  for (const alias of ['US/Eastern', 'Canada/Eastern', 'GB', 'Japan', 'etc/utc', 'Zulu', 'gmt']) {
    compare(`zone alias ${alias}`, () => new I.Intl.DateTimeFormat('en-GB', { timeZone: alias }).resolvedOptions().timeZone, () => new Intl.DateTimeFormat('en-GB', { timeZone: alias }).resolvedOptions().timeZone);
  }
}

// Numbers.
const numbers = [0, -0, 1, -1, 0.5, 1.005, 2.5, -2.5, 1234.5, -1234.5, 0.07, 1e21, 1e-7, 123456789.123456789, 5e-7, 999.9995, 0.000123456, 12345678901234567890, NaN, Infinity, -Infinity, 1.45, 1.55, 0.125, 99.995, -0.0001];
for (let i = 0; i < (quick ? 50 : 3000); i++) numbers.push((rnd(2) ? -1 : 1) * rnd(1e9) / 10 ** rnd(12));
const numberOptions = [undefined, {}, { minimumFractionDigits: 2, maximumFractionDigits: 2 }, { maximumFractionDigits: 0 }, { maximumFractionDigits: 1 }, { minimumFractionDigits: 3 },
  { style: 'percent' }, { style: 'percent', maximumFractionDigits: 1 }, { style: 'currency', currency: 'USD' }, { style: 'currency', currency: 'eur' }, { style: 'currency', currency: 'JPY' },
  { style: 'currency', currency: 'GBP', currencyDisplay: 'code' }, { style: 'currency', currency: 'CAD', currencyDisplay: 'narrowSymbol' }, { style: 'currency', currency: 'CHF' },
  { maximumSignificantDigits: 3 }, { minimumSignificantDigits: 5 }, { minimumSignificantDigits: 2, maximumSignificantDigits: 4 }, { useGrouping: false }, { useGrouping: 'min2' },
  { minimumIntegerDigits: 3 }, { maximumFractionDigits: 2, minimumFractionDigits: 0 }, { style: 'currency', currency: 'USD', maximumFractionDigits: 0 }];
for (const L of LOCALES) {
  for (const o of numberOptions) {
    for (const x of quick ? numbers.slice(0, 40) : numbers) {
      compare(`NF ${L} ${JSON.stringify(o)} ${x}`, () => { const f = new I.Intl.NumberFormat(L, o); return [f.format(x), f.formatToParts(x), f.resolvedOptions()]; },
        () => { const f = new Intl.NumberFormat(L, o); return [f.format(x), f.formatToParts(x), f.resolvedOptions()]; });
    }
  }
  for (const x of [0n, 5n, -1234567n, 12345678901234567890123n]) compare(`NF bigint ${L} ${x}`, () => new I.Intl.NumberFormat(L).format(x), () => new Intl.NumberFormat(L).format(x));
  for (const x of ['1234.5', '-0.005', '1e3', '0.1']) compare(`NF string ${L} ${x}`, () => new I.Intl.NumberFormat(L, { maximumFractionDigits: 2 }).format(x), () => new Intl.NumberFormat(L, { maximumFractionDigits: 2 }).format(x));
}

// ASCII collation.
const ascii = (n) => { let s = ''; for (let i = 0; i < n; i++) s += String.fromCharCode(32 + rnd(95)); return s; };
const pool = ['', 'a', 'A', 'b', 'B', '_', '-x', '1', 'a b', 'ab', 'aB', 'Ab', 'AB', 'a-b', 'a_b', '10', '9', 'Z', 'z', ' ', 'a ', 'a  b'];
for (let i = 0; i < (quick ? 2000 : 200000); i++) {
  const a = rnd(3) ? ascii(rnd(6)) : pool[rnd(pool.length)];
  let b = rnd(3) ? ascii(rnd(6)) : pool[rnd(pool.length)];
  if (rnd(4) === 0) b = a.slice(0, rnd(a.length + 1)) + (rnd(2) ? a.slice(rnd(a.length + 1)).toUpperCase() : ascii(1));
  compare(`collate ${JSON.stringify(a)} ${JSON.stringify(b)}`, () => I.localeCompare(a, b, undefined, undefined), () => a.localeCompare(b));
}
compare('Collator en', () => { const c = new I.Intl.Collator('en'); return [c.compare('a', 'B'), c.resolvedOptions()]; }, () => { const c = new Intl.Collator('en'); return [c.compare('a', 'B'), c.resolvedOptions()]; });
compare('supportedLocalesOf', () => I.Intl.DateTimeFormat.supportedLocalesOf(['en-GB', 'EN', 'en-gb']), () => Intl.DateTimeFormat.supportedLocalesOf(['en-GB', 'EN', 'en-gb']));
compare('getCanonicalLocales', () => I.Intl.getCanonicalLocales(['EN-ca', 'en']), () => Intl.getCanonicalLocales(['EN-ca', 'en']));
compare('pinned clock format()', () => new I.Intl.DateTimeFormat('en-US').format(), () => new Intl.DateTimeFormat('en-US').format(1765411200000));

for (const [k, n] of unsupportedKinds) console.log(`  unsupported ${n}x: ${k}`);
console.log(`intl-diff: ${checks} checks, ${fails} differ, ${unsupported} unsupported`);
process.exit(fails === 0 ? 0 : 1);
