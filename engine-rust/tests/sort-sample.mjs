// Sample of rule 13.10 (V8 TimSort) for the engine test. It prints a program and node's value for
// it, as JSON: { source, expected }. The program sorts random arrays (holes, undefined, repeats)
// with sort and toSorted, with no comparison function and with consistent, inconsistent and
// random ones, and returns the number of comparison calls and a hash of each result.
//
//   node engine-rust/tests/sort-sample.mjs [arrays] [seed]
const count = Number(process.argv[2] ?? 120);
const seed = Number(process.argv[3] ?? 1) >>> 0 || 1;
const src = `let seed = ${seed};
const rnd = () => { seed ^= seed << 13; seed >>>= 0; seed ^= seed >>> 17; seed ^= seed << 5; seed >>>= 0; return seed / 4294967296; };
const out = [];
for (let t = 0; t < ${count}; t++) {
  const n = t % 3 === 0 ? Math.floor(rnd() * 20) : t % 3 === 1 ? Math.floor(rnd() * 600) : Math.floor(rnd() * 3000);
  const a = [];
  for (let i = 0; i < n; i++) {
    const r = rnd();
    if (r < 0.03) a.length = i + 1; else if (r < 0.06) a[i] = undefined; else a[i] = Math.floor(rnd() * (t % 4 === 0 ? 10 : 100000));
  }
  const mode = t % 6;
  let calls = 0;
  const cmp = mode === 0 ? undefined
    : mode === 1 ? (x, y) => { calls++; return x - y; }
    : mode === 2 ? (x, y) => { calls++; return rnd() < 0.5 ? -1 : 1; }
    : mode === 3 ? (x, y) => { calls++; return (x % 7) - (y % 7) || (rnd() < 0.1 ? 1 : 0); }
    : mode === 4 ? (x, y) => { calls++; return rnd() * 4 - 2; }
    : (x, y) => { calls++; return rnd() < 0.2 ? NaN : y - x; };
  const b = t % 2 === 0 ? a.toSorted(cmp) : a.sort(cmp);
  let h = 0;
  for (let i = 0; i < b.length; i++) h = (h * 31 + (b[i] === undefined ? (i in b ? 7 : 13) : b[i])) % 1000000007;
  out.push([n, calls, h, b.length]);
}
return out;`;
process.stdout.write(JSON.stringify({ source: src, expected: new Function(src)() }));
