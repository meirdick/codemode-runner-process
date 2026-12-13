// Writes ../src/intl-data.json: the locale data of the Intl subset (intl.js), taken from node 26
// (ICU 78). Run it with node 26.13, TZ=UTC and LANG=en_US.UTF-8:
//
//   TZ=UTC LANG=en_US.UTF-8 node engine-rust/tools/gen-intl.mjs
//
// The data holds, for en-US, en-GB, en-CA and en: the date patterns of every option set of the
// fields weekday, year, month, day, hour, minute and second (as date part + glue + time part, and
// the option sets where ICU does not compose that way), the dateStyle and timeStyle patterns, the
// month, weekday and day period names, the currency texts and the ASCII collation order.
import { writeFileSync } from 'node:fs';

if (process.env.TZ !== 'UTC' || !process.versions.node.startsWith('26.')) {
  console.error('gen-intl: run with node 26 and TZ=UTC LANG=en_US.UTF-8');
  process.exit(2);
}

const LOCALES = ['en-US', 'en-GB', 'en-CA', 'en'];
const PROBE = new Date(Date.UTC(2026, 10, 29, 13, 5, 9));
const W = ['-', 'narrow', 'short', 'long'];
const Y = ['-', 'numeric', '2-digit'];
const M = ['-', 'numeric', '2-digit', 'narrow', 'short', 'long'];
const D = ['-', 'numeric', '2-digit'];
const T = ['-', 'numeric', '2-digit'];
const STYLES = ['-', 'full', 'long', 'medium', 'short'];
const CODE = { weekday: 'w', year: 'y', month: 'M', day: 'd', hour: 'h', minute: 'm', second: 's', dayPeriod: 'a', timeZoneName: 'z' };
const WIDTH = { numeric: 'n', '2-digit': '2', narrow: 'x', short: 's', long: 'l' };
const CURRENCIES = ['USD', 'EUR', 'GBP', 'JPY', 'CAD', 'AUD', 'CHF', 'CNY', 'INR', 'MXN', 'BRL', 'KRW', 'SEK', 'NOK', 'DKK', 'NZD', 'SGD', 'HKD', 'ZAR', 'PLN', 'ILS', 'AED', 'SAR', 'THB', 'IDR', 'PHP', 'CZK', 'HUF', 'TRY', 'RUB'];

// A second date with one-digit fields and a Friday in January shows the width of each field.
const PROBE2 = new Date(Date.UTC(2026, 0, 2, 3, 4, 5));
const widthOf = (type, value, locale) => {
  if (type === 'year') return value.length === 2 ? '2' : 'n';
  if (type === 'month') {
    if (/^\d+$/.test(value)) return value.length === 2 ? '2' : 'n';
    for (const w of ['narrow', 'short', 'long']) if (new Intl.DateTimeFormat(locale, { month: w, timeZone: 'UTC' }).format(PROBE2) === value) return WIDTH[w];
    throw new Error(`month text ${value}`);
  }
  if (type === 'weekday') {
    for (const w of ['narrow', 'short', 'long']) if (new Intl.DateTimeFormat(locale, { weekday: w, timeZone: 'UTC' }).format(PROBE2) === value) return WIDTH[w];
    throw new Error(`weekday text ${value}`);
  }
  return value.length === 2 ? '2' : 'n';
};
const pattern = (f) => {
  const r = f.resolvedOptions();
  const one = f.formatToParts(PROBE);
  const two = f.formatToParts(PROBE2);
  if (one.length !== two.length) throw new Error('the two probes give other patterns');
  return one.map((p, i) => {
    if (two[i].type !== p.type) throw new Error('the two probes give other patterns');
    if (p.type === 'literal') {
      if (two[i].value !== p.value) throw new Error('the two probes give other literals');
      return p.value.replace(/[{}\\]/g, (c) => `\\${c}`);
    }
    const c = CODE[p.type];
    if (c === undefined) throw new Error(`unknown part ${p.type}`);
    if (c === 'a') return '{a}';
    if (c === 'z') return `{z${r.timeStyle === 'full' ? 'l' : 's'}}`;
    return `{${c}${widthOf(p.type, two[i].value, r.locale)}}`;
  }).join('');
};
const opts = (o) => Object.fromEntries(Object.entries(o).filter(([, v]) => v !== '-' && v !== undefined));

const dateKeys = [];
for (const w of W) for (const y of Y) for (const m of M) for (const d of D) if (`${w}${y}${m}${d}` !== '----') dateKeys.push([w, y, m, d].join(','));
const timeKeys = [];
for (const hc of ['h12', 'h23']) for (const h of T) for (const mi of T) for (const s of T) {
  if (h === '-' && mi === '-' && s === '-') continue;
  if (h === '-' && hc === 'h23') continue;
  timeKeys.push([h, mi, s, hc].join(','));
}
const styleKeys = [];
for (const ds of STYLES) for (const ts of STYLES) for (const hc of ['h12', 'h23']) {
  if (ds === '-' && ts === '-') continue;
  if (ts === '-' && hc === 'h23') continue;
  styleKeys.push([ds, ts, hc].join(','));
}

const patterns = [];
const index = new Map();
const ref = (p) => {
  if (!index.has(p)) {
    index.set(p, patterns.length);
    patterns.push(p);
  }
  return index.get(p);
};
const GLUES = [];
const glueRef = (g) => {
  if (!GLUES.includes(g)) GLUES.push(g);
  return GLUES.indexOf(g);
};

const locales = {};
for (const L of LOCALES) {
  const mk = (o) => new Intl.DateTimeFormat(L, { timeZone: 'UTC', ...o });
  const months = (w) => Array.from({ length: 12 }, (_, i) => mk({ month: w }).format(Date.UTC(2026, i, 15)));
  const days = (w) => Array.from({ length: 7 }, (_, i) => mk({ weekday: w }).format(Date.UTC(2026, 10, 29 + i)));
  const period = (h) => mk({ hour: 'numeric', hourCycle: 'h12' }).formatToParts(Date.UTC(2026, 0, 1, h)).find((p) => p.type === 'dayPeriod').value;
  const zone = (style) => mk({ timeStyle: style }).formatToParts(PROBE).find((p) => p.type === 'timeZoneName').value;
  const out = {
    hc: {
      default: mk({ hour: 'numeric' }).resolvedOptions().hourCycle,
      true: mk({ hour: 'numeric', hour12: true }).resolvedOptions().hourCycle,
      false: mk({ hour: 'numeric', hour12: false }).resolvedOptions().hourCycle,
    },
    names: { Ms: months('short'), Ml: months('long'), Mx: months('narrow'), ws: days('short'), wl: days('long'), wx: days('narrow'), a: [period(1), period(13)], zs: zone('long'), zl: zone('full') },
    date: dateKeys.map((k) => {
      const [w, y, m, d] = k.split(',');
      return ref(pattern(mk(opts({ weekday: w, year: y, month: m, day: d }))));
    }),
    time: timeKeys.map((k) => {
      const [h, mi, s, hc] = k.split(',');
      return ref(pattern(mk(opts({ hour: h, minute: mi, second: s, hourCycle: hc }))));
    }),
    styles: styleKeys.map((k) => {
      const [ds, ts, hc] = k.split(',');
      return ref(pattern(mk(opts({ dateStyle: ds, timeStyle: ts, hourCycle: ts === '-' ? undefined : hc }))));
    }),
    glue: [],
    exceptions: {},
    currency: {},
  };
  const timeHm = patterns[out.time[timeKeys.indexOf('numeric,numeric,-,h12')]];
  out.glue = dateKeys.map((k, i) => {
    const [w, y, m, d] = k.split(',');
    const full = pattern(mk(opts({ weekday: w, year: y, month: m, day: d, hour: 'numeric', minute: 'numeric', hourCycle: 'h12' })));
    const dp = patterns[out.date[i]];
    return full.startsWith(dp) && full.endsWith(timeHm) ? glueRef(full.slice(dp.length, full.length - timeHm.length)) : -1;
  });
  dateKeys.forEach((dk, i) => {
    const [w, y, m, d] = dk.split(',');
    timeKeys.forEach((tk, j) => {
      const [h, mi, s, hc] = tk.split(',');
      const real = pattern(mk({ ...opts({ weekday: w, year: y, month: m, day: d, hour: h, minute: mi, second: s }), hourCycle: hc }));
      const g = out.glue[i];
      const composed = g < 0 ? null : patterns[out.date[i]] + GLUES[g] + patterns[out.time[j]];
      if (composed !== real) out.exceptions[`${i};${j}`] = ref(real);
    });
  });
  for (const c of CURRENCIES) {
    const prefix = (display) => new Intl.NumberFormat(L, { style: 'currency', currency: c, currencyDisplay: display }).formatToParts(1)
      .filter((p) => p.type === 'currency' || p.type === 'literal').map((p) => p.value);
    out.currency[c] = { symbol: prefix('symbol'), narrowSymbol: prefix('narrowSymbol'), code: prefix('code') };
  }
  locales[L] = out;
}

const digits = Object.fromEntries(CURRENCIES.map((c) => [c, new Intl.NumberFormat('en', { style: 'currency', currency: c }).resolvedOptions().maximumFractionDigits]));
const chars = [];
for (let c = 32; c < 127; c++) chars.push(String.fromCharCode(c));
const base = new Intl.Collator('en', { sensitivity: 'base' });
const order = [];
for (const c of [...chars].sort(new Intl.Collator('en').compare)) {
  const last = order[order.length - 1];
  if (last !== undefined && base.compare(last[0], c) === 0) order[order.length - 1] += c;
  else order.push(c);
}

const data = { node: process.versions.node, icu: process.versions.icu, dateKeys, timeKeys, styleKeys, patterns, glues: GLUES, locales, digits, collation: order };
writeFileSync(new URL('../src/intl-data.json', import.meta.url), `${JSON.stringify(data)}\n`);
console.log(`intl-data.json: ${patterns.length} patterns, ${JSON.stringify(data).length} bytes, exceptions ${LOCALES.map((L) => Object.keys(locales[L].exceptions).length).join('/')}`);
