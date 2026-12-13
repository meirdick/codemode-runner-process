// The cases of the runner test intl-zones-exact (rule 13.9): node's text for the seven claimed
// time zones, over the whole range that the engine claims for each zone: every change of offset
// (found by a daily scan, then to the minute), the minutes around it, and noon on the 1st of each
// month. Prints JSON: [[zone, t, textA, textB], ...]. textA uses fixed fields with hourCycle h23,
// textB is toLocaleString('en-US', { timeZone }).
//
//   TZ=UTC LANG=en_US.UTF-8 node engine-rust/tests/zone-sample.mjs
const RANGES = {
  'America/Toronto': [2007, 2099], 'America/New_York': [2007, 2099], 'America/Chicago': [2007, 2099], 'America/Los_Angeles': [2007, 2099],
  'Europe/London': [1996, 2099], 'Europe/Paris': [1996, 2099], 'Asia/Tokyo': [1952, 2099],
};
const fields = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', weekday: 'short' };
const out = [];
for (const [zone, [from, to]] of Object.entries(RANGES)) {
  const a = new Intl.DateTimeFormat('en-US', { ...fields, timeZone: zone });
  const offset = (t) => {
    const p = Object.fromEntries(a.formatToParts(t).map((x) => [x.type, x.value]));
    return (Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute, +p.second) - Math.floor(t / 1000) * 1000) / 60000;
  };
  const add = (t) => out.push([zone, t, a.format(t), new Date(t).toLocaleString('en-US', { timeZone: zone })]);
  const start = Date.UTC(from, 0, 1);
  const end = Date.UTC(to, 11, 31, 23, 59);
  let previous = offset(start);
  for (let t = start; t <= end; t += 86_400_000) {
    const now = offset(t);
    if (now !== previous) {
      // Find the change to the minute, then take the instants around it.
      let lo = t - 86_400_000;
      let hi = t;
      while (hi - lo > 60_000) {
        const mid = lo + Math.floor((hi - lo) / 120_000) * 60_000;
        if (offset(mid) === previous) lo = mid; else hi = mid;
      }
      for (const d of [-7_200_000, -3_600_000, -60_000, -1_000, 0, 1_000, 60_000, 3_600_000, 7_200_000]) add(hi + d);
      previous = now;
    }
    if (new Date(t).getUTCDate() === 1) add(t + 12 * 3_600_000);
  }
}
console.log(JSON.stringify(out));
