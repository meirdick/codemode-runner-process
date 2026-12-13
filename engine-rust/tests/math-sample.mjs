// Sample of rule 13.11 (V8 Math doubles) for the engine test. It prints a program and the values
// that node gives for it, as JSON: { source, expected }. The program calls each Math function of
// the rule, the ** operator and Number.prototype.toString(radix) on random inputs, and returns one
// text per call; the engine must give the same texts.
//
//   node engine-rust/tests/math-sample.mjs [perFunction] [seed]
const n = Number(process.argv[2] ?? 300);
let s = Number(process.argv[3] ?? 1) >>> 0 || 1;
const rnd = () => { s ^= s << 13; s >>>= 0; s ^= s >>> 17; s ^= s << 5; s >>>= 0; return s / 4294967296; };
const bitsRandom = () => {
  const b = new Uint32Array(2);
  b[0] = (rnd() * 2 ** 32) >>> 0;
  b[1] = (rnd() * 2 ** 32) >>> 0;
  return new Float64Array(b.buffer)[0];
};
const lit = (x) => (Object.is(x, -0) ? '-0' : Number.isNaN(x) ? 'NaN' : x === Infinity ? 'Infinity' : x === -Infinity ? '-Infinity' : String(x));
const ranges = {
  sin: 1e3, cos: 1e3, tan: 1e3, asin: 1, acos: 1, atan: 50, exp: 700, log: 1e6, log1p: 1e3, expm1: 40, log2: 1e9, log10: 1e9,
  sinh: 30, cosh: 30, tanh: 5, asinh: 1e4, acosh: 1e5, atanh: 1, cbrt: 1e6, atan2: 10, pow: 5, hypot: 10,
};
let src = 'const S = (v) => Object.is(v, -0) ? "-0" : String(v); const out = [];\n';
for (const [f, r] of Object.entries(ranges)) {
  const list = [];
  for (let i = 0; i < n; i++) {
    const kind = i % 5;
    const x = kind === 0 ? (rnd() * 2 - 1) * r : kind === 1 ? (rnd() * 2 - 1) * r * 1e-3 : kind === 2 ? (rnd() * 2 - 1) * r * 10 : kind === 3 ? bitsRandom() : (rnd() * 2 - 1) * 1e-8;
    if (f === 'pow') list.push([rnd() * 2 * (kind === 3 ? 100 : 3), (rnd() * 2 - 1) * (kind === 2 ? 300 : 20)]);
    else if (f === 'atan2' || f === 'hypot') list.push([x, (rnd() * 2 - 1) * r * (kind === 4 ? 1e-6 : 1)]);
    else list.push([x]);
  }
  src += `for (const a of [${list.map((a) => `[${a.map(lit).join(',')}]`).join(',')}]) out.push(${JSON.stringify(f)} + " " + a.map(S).join(",") + " = " + S(Math.${f}(...a)));\n`;
}
const radix = [];
for (let i = 0; i < n; i++) radix.push([i % 3 === 0 ? bitsRandom() : (rnd() * 2 - 1) * 10 ** Math.floor(rnd() * 30 - 10), 2 + Math.floor(rnd() * 35)]);
src += `for (const a of [${radix.filter((a) => Number.isFinite(a[0])).map((a) => `[${a.map(lit).join(',')}]`).join(',')}]) out.push("radix " + S(a[0]) + "," + a[1] + " = " + a[0].toString(a[1]));\n`;
const powOp = [];
for (let i = 0; i < n; i++) powOp.push([rnd() * 10, (rnd() * 2 - 1) * 40]);
src += `for (const a of [${powOp.map((a) => `[${a.map(lit).join(',')}]`).join(',')}]) out.push("** " + a.join(",") + " = " + S(a[0] ** a[1]));\nreturn out;`;
process.stdout.write(JSON.stringify({ source: src, expected: new Function(src)() }));
