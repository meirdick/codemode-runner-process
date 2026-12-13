// The Intl subset of the process engine (SPEC rule 13.9). QuickJS has no Intl.
//
// It gives the node 26 text for the four locales en-US, en-GB, en-CA and en, for the time zone UTC
// and for seven zones with fixed rules, and `unsupported` for everything else: other options,
// other zones, dates outside the known range. The data (intl-data.json) comes from node 26 by
// tools/gen-intl.mjs. Tests compare this file with node for every option set of the data.
//
// The engine evaluates this file the first time a program uses Intl or a locale method, after the
// program started. So the code uses only the functions that the harness captured before the
// program ran (H), never a method that the program can replace.
(function (H, DATA_TEXT) {
  'use strict';
  const { apply, hasOwn, defineProperty, create, isArray, floor, abs, slice, charCodeAt, fromCharCode, StringCtor, NumberCtor, ObjectCtor,
    toExponential, wmGet, wmSet, WeakMapCtor, TypeErrorCtor, RangeErrorCtor, unsupported, utc, nowMs } = H;
  const DATA = H.parse(DATA_TEXT);
  const LOCALES = ['en-US', 'en-GB', 'en-CA', 'en'];

  const no = (what) => unsupported(`${what} is not available in this runtime.`);
  const push = (list, v) => { list[list.length] = v; };
  const join = (list, sep) => {
    let out = '';
    for (let i = 0; i < list.length; i++) out += (i === 0 ? '' : sep) + list[i];
    return out;
  };
  const lower = (s) => {
    let out = '';
    for (let i = 0; i < s.length; i++) {
      const c = charCodeAt(s, i);
      out += c >= 65 && c <= 90 ? fromCharCode(c + 32) : s[i];
    }
    return out;
  };
  const upper = (s) => {
    let out = '';
    for (let i = 0; i < s.length; i++) {
      const c = charCodeAt(s, i);
      out += c >= 97 && c <= 122 ? fromCharCode(c - 32) : s[i];
    }
    return out;
  };
  const pad = (n, w) => {
    let s = StringCtor(n);
    while (s.length < w) s = '0' + s;
    return s;
  };
  const indexIn = (list, v) => {
    for (let i = 0; i < list.length; i++) if (list[i] === v) return i;
    return -1;
  };
  const own = (o, k) => (hasOwn(o, k) ? o[k] : undefined);

  // ---- locales ----
  // The harness checked each locale (rule 13.9) before this runs.
  const canonical = (tag) => {
    const l = lower(tag);
    for (let i = 0; i < LOCALES.length; i++) if (lower(LOCALES[i]) === l) return LOCALES[i];
    return no(`The locale "${tag}"`);
  };
  const localeList = (locales) => {
    const out = [];
    if (locales === undefined) return out;
    if (typeof locales === 'string') {
      push(out, canonical(locales));
      return out;
    }
    if (!isArray(locales)) return no('A locale list that is not an array');
    for (let i = 0; i < locales.length; i++) {
      const item = locales[i];
      if (typeof item !== 'string' && (typeof item !== 'object' || item === null)) return no('A locale that is not a string');
      const tag = canonical(StringCtor(item));
      if (indexIn(out, tag) < 0) push(out, tag);
    }
    return out;
  };
  const resolveLocale = (locales) => {
    const list = localeList(locales);
    return list.length === 0 ? 'en-US' : list[0];
  };
  const optionsObject = (options) => {
    if (options === undefined) return create(null);
    if (options === null) return no('Options of null');
    return ObjectCtor(options);
  };
  const stringOption = (o, name, allowed) => {
    const v = o[name];
    if (v === undefined) return undefined;
    const s = StringCtor(v);
    if (indexIn(allowed, s) < 0) return no(`The option ${name}: "${s}"`);
    return s;
  };
  const matcher = (o) => stringOption(o, 'localeMatcher', ['lookup', 'best fit']);

  // ---- numbers ----
  // The exact decimal of a number: ICU formats the shortest text that reads back as the double.
  const decimalOf = (x) => {
    if (x === 0) return { digits: '0', exp: 0 };
    const t = toExponential(x);
    let i = 0;
    let digits = '';
    while (t[i] !== 'e') {
      if (t[i] !== '.') digits += t[i];
      i++;
    }
    return { digits, exp: NumberCtor(slice(t, i + 1)) };
  };
  const decimalOfText = (text) => {
    // [+-]digits[.digits][e[+-]digits], already trimmed and checked.
    let i = 0;
    let negative = false;
    if (text[0] === '+' || text[0] === '-') {
      negative = text[0] === '-';
      i = 1;
    }
    let int = '';
    let frac = '';
    while (i < text.length && text[i] >= '0' && text[i] <= '9') int += text[i++];
    if (text[i] === '.') {
      i++;
      while (i < text.length && text[i] >= '0' && text[i] <= '9') frac += text[i++];
    }
    let e = 0;
    if (text[i] === 'e' || text[i] === 'E') e = NumberCtor(slice(text, i + 1));
    let digits = int + frac;
    let exp = int.length - 1 + e;
    let k = 0;
    while (k < digits.length - 1 && digits[k] === '0') {
      k++;
      exp--;
    }
    digits = slice(digits, k);
    if (digits === '0' || digits === '') return { negative, digits: '0', exp: 0 };
    let end = digits.length;
    while (end > 1 && digits[end - 1] === '0') end--;
    return { negative, digits: slice(digits, 0, end), exp };
  };
  // Round half away from zero (ICU halfExpand) to keep `keep` digits of `digits`.
  const roundDigits = (digits, exp, keep) => {
    if (keep < 0) return { digits: '0', exp: 0, zero: true };
    if (digits.length <= keep) return { digits, exp, zero: digits === '0' };
    const up = charCodeAt(digits, keep) >= 53;
    let d = slice(digits, 0, keep);
    let e = exp;
    if (up) {
      let i = d.length - 1;
      let out = '';
      let carry = true;
      while (i >= 0) {
        const c = charCodeAt(d, i) - 48 + (carry ? 1 : 0);
        carry = c === 10;
        out = fromCharCode(48 + (c % 10)) + out;
        i--;
      }
      if (carry) {
        out = '1' + out;
        e++;
      }
      d = out;
    }
    if (d === '') return { digits: '0', exp: 0, zero: true };
    let end = d.length;
    while (end > 1 && d[end - 1] === '0') end--;
    return { digits: slice(d, 0, end), exp: e, zero: false };
  };
  // Integer and fraction texts of a decimal.
  const split = (digits, exp, zero) => {
    if (zero) return ['0', ''];
    if (exp >= 0) {
      let int = slice(digits, 0, exp + 1);
      while (int.length < exp + 1) int += '0';
      return [int, slice(digits, exp + 1)];
    }
    let frac = '';
    for (let i = 0; i < -exp - 1; i++) frac += '0';
    return ['0', frac + digits];
  };
  const NF_DEFAULTS = { decimal: [0, 3], percent: [0, 0] };
  const digitOption = (o, name, min, max) => {
    const v = o[name];
    if (v === undefined) return undefined;
    const n = NumberCtor(v);
    if (n !== n || n < min || n > max) return no(`The option ${name}: ${StringCtor(v)}`);
    return floor(n);
  };
  const numberFormatState = (locales, options) => {
    const o = optionsObject(options);
    const locale = resolveLocale(locales);
    matcher(o);
    stringOption(o, 'numberingSystem', ['latn']);
    const style = stringOption(o, 'style', ['decimal', 'percent', 'currency']) ?? 'decimal';
    let currency = o.currency;
    if (currency !== undefined) {
      currency = upper(StringCtor(currency));
      if (!hasOwn(DATA.digits, currency)) return no(`The currency ${currency}`);
    }
    if (style === 'currency' && currency === undefined) return no('The currency style without a currency');
    const currencyDisplay = stringOption(o, 'currencyDisplay', ['symbol', 'narrowSymbol', 'code']) ?? 'symbol';
    stringOption(o, 'currencySign', ['standard']);
    if (o.unit !== undefined) return no('The option unit');
    stringOption(o, 'notation', ['standard']);
    const mnid = digitOption(o, 'minimumIntegerDigits', 1, 21) ?? 1;
    let mnfd = digitOption(o, 'minimumFractionDigits', 0, 100);
    let mxfd = digitOption(o, 'maximumFractionDigits', 0, 100);
    let mnsd = digitOption(o, 'minimumSignificantDigits', 1, 21);
    let mxsd = digitOption(o, 'maximumSignificantDigits', 1, 21);
    if (o.roundingIncrement !== undefined && NumberCtor(o.roundingIncrement) !== 1) return no('The option roundingIncrement');
    stringOption(o, 'roundingMode', ['halfExpand']);
    stringOption(o, 'roundingPriority', ['auto']);
    stringOption(o, 'trailingZeroDisplay', ['auto']);
    const g = o.useGrouping;
    let grouping = 'auto';
    if (g !== undefined) {
      if (g === true || g === 'true' || g === 'always') grouping = 'always';
      else if (g === false || g === 'false' || g === null || g === 0 || g === '') grouping = false;
      else if (g === 'auto' || g === 'min2') grouping = g;
      else return no(`The option useGrouping: ${StringCtor(g)}`);
    }
    stringOption(o, 'signDisplay', ['auto']);
    const cd = style === 'currency' ? DATA.digits[currency] : 0;
    const defaults = style === 'currency' ? [cd, cd] : NF_DEFAULTS[style];
    const dmin = defaults[0];
    const dmax = defaults[1];
    const useSig = mnsd !== undefined || mxsd !== undefined;
    if (useSig) {
      mnsd = mnsd ?? 1;
      mxsd = mxsd ?? 21;
      if (mxsd < mnsd) return no('maximumSignificantDigits under minimumSignificantDigits');
    } else if (mnfd !== undefined || mxfd !== undefined) {
      if (mnfd === undefined) mnfd = mxfd < dmin ? mxfd : dmin;
      else if (mxfd === undefined) mxfd = mnfd > dmax ? mnfd : dmax;
      else if (mnfd > mxfd) return no('maximumFractionDigits under minimumFractionDigits');
    } else {
      mnfd = dmin;
      mxfd = dmax;
    }
    return { locale, style, currency, currencyDisplay, mnid, mnfd, mxfd, mnsd, mxsd, useSig, grouping };
  };
  const groupInt = (int, grouping) => {
    if (grouping === false || int.length < (grouping === 'min2' ? 5 : 4)) return [int];
    const out = [];
    let first = int.length % 3;
    if (first === 0) first = 3;
    push(out, slice(int, 0, first));
    for (let i = first; i < int.length; i += 3) push(out, slice(int, i, i + 3));
    return out;
  };
  // value: { negative, digits, exp } | { nan } | { infinity, negative }
  const numberParts = (s, value) => {
    const parts = [];
    const part = (type, v) => push(parts, { type, value: v });
    if (value.negative) part('minusSign', '-');
    if (s.style === 'currency') {
      const prefix = DATA.locales[s.locale].currency[s.currency][s.currencyDisplay];
      part('currency', prefix[0]);
      // ICU puts the space between a currency code and digits only.
      if (prefix.length > 1 && !value.nan && !value.infinity) part('literal', prefix[1]);
    }
    if (value.nan) part('nan', 'NaN');
    else if (value.infinity) part('infinity', '∞');
    else {
      let exp = value.exp;
      if (s.style === 'percent') exp += 2;
      let int;
      let frac;
      if (s.useSig) {
        const r = roundDigits(value.digits, exp, s.mxsd);
        const pieces = split(r.digits, r.exp, r.zero);
        int = pieces[0];
        frac = pieces[1];
        const have = r.zero ? 1 : r.digits.length;
        let need = s.mnsd - have;
        if (r.zero) {
          need = s.mnsd - 1;
        } else if (r.exp + 1 > r.digits.length) {
          need = s.mnsd - (r.exp + 1);
        }
        while (need > 0) {
          frac += '0';
          need--;
        }
      } else {
        const r = roundDigits(value.digits, exp, exp + 1 + s.mxfd);
        const pieces = split(r.digits, r.exp, r.zero);
        int = pieces[0];
        frac = pieces[1];
        while (frac.length < s.mnfd) frac += '0';
      }
      while (int.length < s.mnid) int = '0' + int;
      const groups = groupInt(int, s.grouping);
      for (let i = 0; i < groups.length; i++) {
        if (i > 0) part('group', ',');
        part('integer', groups[i]);
      }
      if (frac.length > 0) {
        part('decimal', '.');
        part('fraction', frac);
      }
    }
    if (s.style === 'percent') part('percentSign', '%');
    return parts;
  };
  const NUMERIC_TEXT = /^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/;
  const numberValue = (x) => {
    if (typeof x === 'bigint') {
      const negative = x < 0n;
      const digitsText = StringCtor(negative ? -x : x);
      const d = decimalOfText(digitsText);
      return { negative, digits: d.digits, exp: d.exp };
    }
    if (typeof x === 'string') {
      const t = H.trim(x);
      if (!H.test(NUMERIC_TEXT, t)) return no('NumberFormat of this string');
      return decimalOfText(t);
    }
    const n = NumberCtor(x);
    if (n !== n) return { nan: true };
    const negative = n < 0 || (n === 0 && 1 / n < 0);
    if (n === Infinity || n === -Infinity) return { infinity: true, negative };
    const d = decimalOf(abs(n));
    return { negative, digits: d.digits, exp: d.exp };
  };
  const partsText = (parts) => {
    let out = '';
    for (let i = 0; i < parts.length; i++) out += parts[i].value;
    return out;
  };
  const numberResolved = (s) => {
    const r = { locale: s.locale, numberingSystem: 'latn', style: s.style };
    if (s.style === 'currency') {
      r.currency = s.currency;
      r.currencyDisplay = s.currencyDisplay;
      r.currencySign = 'standard';
    }
    r.minimumIntegerDigits = s.mnid;
    if (s.useSig) {
      r.minimumSignificantDigits = s.mnsd;
      r.maximumSignificantDigits = s.mxsd;
    } else {
      r.minimumFractionDigits = s.mnfd;
      r.maximumFractionDigits = s.mxfd;
    }
    r.useGrouping = s.grouping;
    r.notation = 'standard';
    r.signDisplay = 'auto';
    r.roundingIncrement = 1;
    r.roundingMode = 'halfExpand';
    r.roundingPriority = 'auto';
    r.trailingZeroDisplay = 'auto';
    return r;
  };

  // ---- collation ----
  // ICU root order for U+0020 to U+007E: primary groups, then lower case before upper case.
  const PRIMARY = create(null);
  for (let g = 0; g < DATA.collation.length; g++) {
    const group = DATA.collation[g];
    for (let i = 0; i < group.length; i++) PRIMARY[group[i]] = g;
  }
  const asciiOnly = (s) => {
    for (let i = 0; i < s.length; i++) {
      const c = charCodeAt(s, i);
      if (c < 32 || c > 126) return false;
    }
    return true;
  };
  const collate = (a, b) => {
    if (!asciiOnly(a) || !asciiOnly(b)) return no('localeCompare of text outside U+0020 to U+007E');
    const n = a.length < b.length ? a.length : b.length;
    for (let i = 0; i < n; i++) {
      const x = PRIMARY[a[i]];
      const y = PRIMARY[b[i]];
      if (x !== y) return x < y ? -1 : 1;
    }
    if (a.length !== b.length) return a.length < b.length ? -1 : 1;
    for (let i = 0; i < n; i++) {
      const x = charCodeAt(a, i);
      const y = charCodeAt(b, i);
      if (x !== y) {
        // Same primary: the same letter in another case. Lower case first.
        return x > y ? -1 : 1;
      }
    }
    return 0;
  };
  const collatorState = (locales, options) => {
    const o = optionsObject(options);
    const locale = resolveLocale(locales);
    stringOption(o, 'usage', ['sort']);
    matcher(o);
    stringOption(o, 'collation', ['default']);
    if (o.numeric !== undefined && o.numeric !== false) return no('The collator option numeric');
    stringOption(o, 'caseFirst', ['false']);
    stringOption(o, 'sensitivity', ['variant']);
    if (o.ignorePunctuation !== undefined && o.ignorePunctuation !== false) return no('The collator option ignorePunctuation');
    return { locale };
  };

  // ---- time zones ----
  const UTC_NAMES = ['utc', 'etc/utc', 'gmt', 'etc/gmt', 'uct', 'etc/uct', 'zulu', 'etc/zulu', 'universal', 'etc/universal', 'gmt0', 'etc/gmt0', 'etc/gmt+0', 'etc/gmt-0', 'gmt+0', 'gmt-0', 'greenwich', 'etc/greenwich'];
  const ZONES = {
    'america/new_york': ['America/New_York', 'us', -300], 'us/eastern': ['America/New_York', 'us', -300],
    'america/toronto': ['America/Toronto', 'us', -300], 'canada/eastern': ['America/Toronto', 'us', -300], 'america/montreal': ['America/Toronto', 'us', -300],
    'america/chicago': ['America/Chicago', 'us', -360], 'us/central': ['America/Chicago', 'us', -360],
    'america/los_angeles': ['America/Los_Angeles', 'us', -480], 'us/pacific': ['America/Los_Angeles', 'us', -480],
    'europe/london': ['Europe/London', 'eu', 0], 'gb': ['Europe/London', 'eu', 0], 'europe/belfast': ['Europe/London', 'eu', 0],
    'europe/paris': ['Europe/Paris', 'eu', 60],
    'asia/tokyo': ['Asia/Tokyo', 'none', 540], 'japan': ['Asia/Tokyo', 'none', 540],
  };
  const resolveZone = (value) => {
    if (value === undefined) return { name: 'UTC', rule: 'utc', base: 0 };
    const text = StringCtor(value);
    const key = lower(text);
    if (indexIn(UTC_NAMES, key) >= 0) return { name: 'UTC', rule: 'utc', base: 0 };
    if (hasOwn(ZONES, key)) {
      const z = ZONES[key];
      return { name: z[0], rule: z[1], base: z[2] };
    }
    return no(`The time zone "${text}"`);
  };
  const DAY = 86400000;
  // The day number (days since 1970-01-01) of the n-th Sunday of a month; n = -1 is the last.
  const sunday = (year, month, n) => {
    if (n > 0) {
      const first = floor(utc(year, month, 1) / DAY);
      const dow = (first + 4) % 7; // 1970-01-01 was a Thursday
      return first + ((7 - dow) % 7) + (n - 1) * 7;
    }
    const last = floor(utc(year, month + 1, 1) / DAY) - 1;
    const dow = (last + 4) % 7;
    return last - dow;
  };
  // The UTC offset in minutes of a zone at the instant t.
  const offsetAt = (zone, t) => {
    if (zone.rule === 'utc') return 0;
    const year = H.yearOf(t);
    if (zone.rule === 'none') {
      if (year < 1952 || year > 2099) return no('This date in the time zone ' + zone.name);
      return zone.base;
    }
    if (zone.rule === 'us') {
      if (year < 2007 || year > 2099) return no('This date in the time zone ' + zone.name);
      // Second Sunday of March 02:00 local standard time to first Sunday of November 02:00 local daylight time.
      const start = sunday(year, 2, 2) * DAY + 2 * 3600000 - zone.base * 60000;
      const end = sunday(year, 10, 1) * DAY + 2 * 3600000 - (zone.base + 60) * 60000;
      return t >= start && t < end ? zone.base + 60 : zone.base;
    }
    // EU: last Sunday of March 01:00 UTC to last Sunday of October 01:00 UTC.
    if (year < 1996 || year > 2099) return no('This date in the time zone ' + zone.name);
    const start = sunday(year, 2, -1) * DAY + 3600000;
    const end = sunday(year, 9, -1) * DAY + 3600000;
    return t >= start && t < end ? zone.base + 60 : zone.base;
  };

  // ---- dates ----
  const parsePattern = (text) => {
    const out = [];
    let lit = '';
    for (let i = 0; i < text.length; i++) {
      const c = text[i];
      if (c === '\\') {
        lit += text[++i];
      } else if (c === '{') {
        if (lit !== '') push(out, lit);
        lit = '';
        let j = i + 1;
        let tok = '';
        while (text[j] !== '}') tok += text[j++];
        push(out, { f: tok[0], w: slice(tok, 1) });
        i = j;
      } else lit += c;
    }
    if (lit !== '') push(out, lit);
    return out;
  };
  const DATE_FIELDS = ['weekday', 'year', 'month', 'day'];
  const TIME_FIELDS = ['hour', 'minute', 'second'];
  const FIELD_NAME = { w: 'weekday', y: 'year', M: 'month', d: 'day', h: 'hour', m: 'minute', s: 'second', a: 'dayPeriod', z: 'timeZoneName' };
  const WIDTH_NAME = { n: 'numeric', 2: '2-digit', x: 'narrow', s: 'short', l: 'long' };
  const FIELD_VALUES = {
    weekday: ['narrow', 'short', 'long'], year: ['numeric', '2-digit'], month: ['numeric', '2-digit', 'narrow', 'short', 'long'],
    day: ['numeric', '2-digit'], hour: ['numeric', '2-digit'], minute: ['numeric', '2-digit'], second: ['numeric', '2-digit'],
  };
  const STYLE_VALUES = ['full', 'long', 'medium', 'short'];
  // required: 'any' | 'date' | 'time'; defaults: 'date' | 'time' | 'all'.
  const dateFormatState = (locales, options, required, defaults) => {
    const o = optionsObject(options);
    const locale = resolveLocale(locales);
    const L = DATA.locales[locale];
    matcher(o);
    stringOption(o, 'calendar', ['gregory']);
    stringOption(o, 'numberingSystem', ['latn']);
    const hour12 = o.hour12;
    const hourCycle = stringOption(o, 'hourCycle', ['h11', 'h12', 'h23', 'h24']);
    const zone = resolveZone(o.timeZone);
    const fields = create(null);
    for (let i = 0; i < DATE_FIELDS.length; i++) fields[DATE_FIELDS[i]] = stringOption(o, DATE_FIELDS[i], FIELD_VALUES[DATE_FIELDS[i]]);
    if (o.era !== undefined) return no('The option era');
    if (o.dayPeriod !== undefined) return no('The option dayPeriod');
    for (let i = 0; i < TIME_FIELDS.length; i++) fields[TIME_FIELDS[i]] = stringOption(o, TIME_FIELDS[i], FIELD_VALUES[TIME_FIELDS[i]]);
    if (o.fractionalSecondDigits !== undefined) return no('The option fractionalSecondDigits');
    if (o.timeZoneName !== undefined) return no('The option timeZoneName');
    stringOption(o, 'formatMatcher', ['best fit']);
    const dateStyle = stringOption(o, 'dateStyle', STYLE_VALUES);
    const timeStyle = stringOption(o, 'timeStyle', STYLE_VALUES);
    let hasDate = false;
    let hasTime = false;
    for (let i = 0; i < DATE_FIELDS.length; i++) if (fields[DATE_FIELDS[i]] !== undefined) hasDate = true;
    for (let i = 0; i < TIME_FIELDS.length; i++) if (fields[TIME_FIELDS[i]] !== undefined) hasTime = true;
    const styled = dateStyle !== undefined || timeStyle !== undefined;
    if (styled && (hasDate || hasTime)) return no('dateStyle or timeStyle together with date fields');
    if (required === 'date' && timeStyle !== undefined) return no('timeStyle in toLocaleDateString');
    if (required === 'time' && dateStyle !== undefined) return no('dateStyle in toLocaleTimeString');
    let needDefaults = !styled;
    if ((required === 'date' || required === 'any') && hasDate) needDefaults = false;
    if ((required === 'time' || required === 'any') && hasTime) needDefaults = false;
    if (needDefaults && (defaults === 'date' || defaults === 'all')) {
      fields.year = 'numeric';
      fields.month = 'numeric';
      fields.day = 'numeric';
    }
    if (needDefaults && (defaults === 'time' || defaults === 'all')) {
      fields.hour = 'numeric';
      fields.minute = 'numeric';
      fields.second = 'numeric';
    }
    let hc;
    if (hour12 !== undefined) hc = hour12 ? L.hc.true : L.hc.false;
    else hc = hourCycle ?? L.hc.default;
    const usesHour = styled ? timeStyle !== undefined : fields.hour !== undefined;
    if (usesHour && hc !== 'h12' && hc !== 'h23') return no(`The hour cycle ${hc}`);
    let index;
    if (styled) {
      index = L.styles[indexIn(DATA.styleKeys, `${dateStyle ?? '-'},${timeStyle ?? '-'},${timeStyle === undefined ? 'h12' : hc}`)];
    } else {
      const dk = `${fields.weekday ?? '-'},${fields.year ?? '-'},${fields.month ?? '-'},${fields.day ?? '-'}`;
      const tk = `${fields.hour ?? '-'},${fields.minute ?? '-'},${fields.second ?? '-'},${fields.hour === undefined ? 'h12' : hc}`;
      const di = indexIn(DATA.dateKeys, dk);
      const ti = indexIn(DATA.timeKeys, tk);
      if (di >= 0 && ti >= 0) {
        const ex = own(L.exceptions, `${di};${ti}`);
        index = ex !== undefined ? ex : -1;
        if (ex === undefined) {
          const g = L.glue[di];
          if (g < 0) return no('This set of date options');
          index = { text: DATA.patterns[L.date[di]] + DATA.glues[g] + DATA.patterns[L.time[ti]] };
        }
      } else if (di >= 0) index = L.date[di];
      else index = L.time[ti];
    }
    const text = typeof index === 'number' ? DATA.patterns[index] : index.text;
    const pattern = parsePattern(text);
    let hasHour = false;
    for (let i = 0; i < pattern.length; i++) if (typeof pattern[i] !== 'string' && pattern[i].f === 'h') hasHour = true;
    return { locale, zone, pattern, hc: hasHour ? hc : undefined, dateStyle, timeStyle };
  };
  const dateResolved = (s) => {
    const r = { locale: s.locale, calendar: 'gregory', numberingSystem: 'latn', timeZone: s.zone.name };
    if (s.hc !== undefined) {
      r.hourCycle = s.hc;
      r.hour12 = s.hc === 'h12';
    }
    if (s.dateStyle !== undefined || s.timeStyle !== undefined) {
      if (s.dateStyle !== undefined) r.dateStyle = s.dateStyle;
      if (s.timeStyle !== undefined) r.timeStyle = s.timeStyle;
      return r;
    }
    // V8 reads the fields back from the ICU pattern, also from letters inside literal text
    // ("(second: s)"). Such option sets are not exact here.
    for (let i = 0; i < s.pattern.length; i++) {
      const p = s.pattern[i];
      if (typeof p !== 'string') continue;
      for (let k = 0; k < p.length; k++) {
        const c = charCodeAt(p, k) | 32;
        if (c >= 97 && c <= 122 && !(p[k] === 'a' && p[k + 1] === 't') && !(p[k] === 't' && p[k - 1] === 'a')) return no('resolvedOptions() of this set of date options');
      }
    }
    const order = ['w', 'y', 'M', 'd', 'h', 'm', 's'];
    for (let k = 0; k < order.length; k++) {
      for (let i = 0; i < s.pattern.length; i++) {
        const p = s.pattern[i];
        if (typeof p !== 'string' && p.f === order[k]) r[FIELD_NAME[p.f]] = WIDTH_NAME[p.w];
      }
    }
    return r;
  };
  const timeValue = (date) => {
    const x = date === undefined ? nowMs : NumberCtor(date);
    if (x !== x || x > 8.64e15 || x < -8.64e15) throw new RangeErrorCtor('Invalid time value');
    return x === 0 ? 0 : (x < 0 ? -floor(-x) : floor(x));
  };
  const dateParts = (s, t) => {
    const local = t + offsetAt(s.zone, t) * 60000;
    const f = H.fields(local);
    if (f.year < 1 || f.year > 9999) return no('This date in Intl');
    const L = DATA.locales[s.locale];
    const parts = [];
    for (let i = 0; i < s.pattern.length; i++) {
      const p = s.pattern[i];
      if (typeof p === 'string') {
        push(parts, { type: 'literal', value: p });
        continue;
      }
      let v;
      switch (p.f) {
        case 'w': v = L.names[`w${p.w}`][f.weekday]; break;
        case 'y': v = p.w === '2' ? pad(f.year % 100, 2) : StringCtor(f.year); break;
        case 'M': v = p.w === 'n' ? StringCtor(f.month + 1) : p.w === '2' ? pad(f.month + 1, 2) : L.names[`M${p.w}`][f.month]; break;
        case 'd': v = p.w === '2' ? pad(f.day, 2) : StringCtor(f.day); break;
        case 'h': {
          const h = s.hc === 'h12' ? (f.hour % 12 === 0 ? 12 : f.hour % 12) : f.hour;
          v = p.w === '2' ? pad(h, 2) : StringCtor(h);
          break;
        }
        case 'm': v = p.w === '2' ? pad(f.minute, 2) : StringCtor(f.minute); break;
        case 's': v = p.w === '2' ? pad(f.second, 2) : StringCtor(f.second); break;
        case 'a': v = L.names.a[f.hour < 12 ? 0 : 1]; break;
        case 'z':
          if (s.zone.name !== 'UTC') return no('A time zone name of a zone other than UTC');
          v = L.names[`z${p.w}`];
          break;
        default: return no('This date pattern');
      }
      push(parts, { type: FIELD_NAME[p.f], value: v });
    }
    return parts;
  };

  // ---- the Intl object ----
  const slots = new WeakMapCtor();
  const state = (self, kind, method) => {
    const s = typeof self === 'object' && self !== null ? wmGet(slots, self) : undefined;
    if (s === undefined || s.kind !== kind) throw new TypeErrorCtor(`Method Intl.${kind}.prototype.${method} called on incompatible receiver`);
    return s.value;
  };
  const method = (obj, name, fn, length) => {
    defineProperty(fn, 'name', { value: name, configurable: true });
    if (length !== undefined) defineProperty(fn, 'length', { value: length, configurable: true });
    defineProperty(obj, name, { value: fn, writable: true, enumerable: false, configurable: true });
  };
  const supportedLocalesOf = function supportedLocalesOf(locales) {
    return localeList(locales);
  };
  const service = (name, make) => {
    const ctor = function (locales, options) {
      const target = new.target === undefined ? ctor : new.target;
      const self = create(target.prototype);
      wmSet(slots, self, { kind: name, value: make(locales, options) });
      return self;
    };
    defineProperty(ctor, 'name', { value: name, configurable: true });
    defineProperty(ctor, 'length', { value: 0, configurable: true });
    const proto = create(H.ObjectPrototype);
    defineProperty(ctor, 'prototype', { value: proto, writable: false, enumerable: false, configurable: false });
    defineProperty(proto, 'constructor', { value: ctor, writable: true, enumerable: false, configurable: true });
    defineProperty(proto, H.toStringTag, { value: `Intl.${name}`, writable: false, enumerable: false, configurable: true });
    method(ctor, 'supportedLocalesOf', function supportedLocalesOf(locales) { return localeList(locales); }, 1);
    return ctor;
  };
  const boundGetter = (proto, name, kind, makeFn) => {
    const cache = new WeakMapCtor();
    const get = function () {
      const s = state(this, kind, name);
      let fn = wmGet(cache, this);
      if (fn === undefined) {
        fn = makeFn(s);
        wmSet(cache, this, fn);
      }
      return fn;
    };
    defineProperty(get, 'name', { value: `get ${name}`, configurable: true });
    defineProperty(proto, name, { get, set: undefined, enumerable: false, configurable: true });
  };

  const NumberFormat = service('NumberFormat', numberFormatState);
  boundGetter(NumberFormat.prototype, 'format', 'NumberFormat', (s) => {
    const fn = (value) => partsText(numberParts(s, numberValue(value)));
    defineProperty(fn, 'name', { value: '', configurable: true });
    return fn;
  });
  method(NumberFormat.prototype, 'formatToParts', function formatToParts(value) { return numberParts(state(this, 'NumberFormat', 'formatToParts'), numberValue(value)); }, 1);
  method(NumberFormat.prototype, 'resolvedOptions', function resolvedOptions() { return numberResolved(state(this, 'NumberFormat', 'resolvedOptions')); }, 0);
  method(NumberFormat.prototype, 'formatRange', function formatRange() { return no('Intl.NumberFormat.prototype.formatRange'); }, 2);
  method(NumberFormat.prototype, 'formatRangeToParts', function formatRangeToParts() { return no('Intl.NumberFormat.prototype.formatRangeToParts'); }, 2);

  const Collator = service('Collator', collatorState);
  boundGetter(Collator.prototype, 'compare', 'Collator', () => {
    const fn = (a, b) => collate(StringCtor(a), StringCtor(b));
    defineProperty(fn, 'name', { value: '', configurable: true });
    return fn;
  });
  method(Collator.prototype, 'resolvedOptions', function resolvedOptions() {
    const s = state(this, 'Collator', 'resolvedOptions');
    return { locale: s.locale, usage: 'sort', sensitivity: 'variant', ignorePunctuation: false, collation: 'default', numeric: false, caseFirst: 'false' };
  }, 0);

  const DateTimeFormat = service('DateTimeFormat', (locales, options) => dateFormatState(locales, options, 'any', 'date'));
  boundGetter(DateTimeFormat.prototype, 'format', 'DateTimeFormat', (s) => {
    const fn = (date) => partsText(dateParts(s, timeValue(date)));
    defineProperty(fn, 'name', { value: '', configurable: true });
    return fn;
  });
  method(DateTimeFormat.prototype, 'formatToParts', function formatToParts(date) { const s = state(this, 'DateTimeFormat', 'formatToParts'); return dateParts(s, timeValue(date)); }, 1);
  method(DateTimeFormat.prototype, 'resolvedOptions', function resolvedOptions() { return dateResolved(state(this, 'DateTimeFormat', 'resolvedOptions')); }, 0);
  method(DateTimeFormat.prototype, 'formatRange', function formatRange() { return no('Intl.DateTimeFormat.prototype.formatRange'); }, 2);
  method(DateTimeFormat.prototype, 'formatRangeToParts', function formatRangeToParts() { return no('Intl.DateTimeFormat.prototype.formatRangeToParts'); }, 2);

  const Intl = create(H.ObjectPrototype);
  method(Intl, 'getCanonicalLocales', function getCanonicalLocales(locales) { return localeList(locales); }, 1);
  method(Intl, 'supportedValuesOf', function supportedValuesOf() { return no('Intl.supportedValuesOf'); }, 1);
  defineProperty(Intl, 'DateTimeFormat', { value: DateTimeFormat, writable: true, enumerable: false, configurable: true });
  defineProperty(Intl, 'NumberFormat', { value: NumberFormat, writable: true, enumerable: false, configurable: true });
  defineProperty(Intl, 'Collator', { value: Collator, writable: true, enumerable: false, configurable: true });
  const missing = ['PluralRules', 'RelativeTimeFormat', 'ListFormat', 'Locale', 'DisplayNames', 'Segmenter', 'DurationFormat'];
  for (let i = 0; i < missing.length; i++) {
    const name = missing[i];
    const ctor = function () { return no(`Intl.${name}`); };
    defineProperty(ctor, 'name', { value: name, configurable: true });
    defineProperty(ctor, 'length', { value: 0, configurable: true });
    method(ctor, 'supportedLocalesOf', function supportedLocalesOf() { return no(`Intl.${name}`); }, 1);
    defineProperty(Intl, name, { value: ctor, writable: true, enumerable: false, configurable: true });
  }
  defineProperty(Intl, H.toStringTag, { value: 'Intl', writable: false, enumerable: false, configurable: true });

  // ---- locale methods of the built-ins ----
  const dateToLocale = (t, locales, options, required, defaults) => {
    const s = dateFormatState(locales, options, required, defaults);
    if (t !== t) return 'Invalid Date';
    return partsText(dateParts(s, t));
  };
  return {
    Intl,
    dateToLocaleString: (t, locales, options) => dateToLocale(t, locales, options, 'any', 'all'),
    dateToLocaleDateString: (t, locales, options) => dateToLocale(t, locales, options, 'date', 'date'),
    dateToLocaleTimeString: (t, locales, options) => dateToLocale(t, locales, options, 'time', 'time'),
    numberToLocaleString: (x, locales, options) => partsText(numberParts(numberFormatState(locales, options), numberValue(x))),
    localeCompare: (a, b, locales, options) => {
      if (options !== undefined) collatorState(locales, options);
      else resolveLocale(locales);
      return collate(a, b);
    },
    offsetAt: (zoneName, t) => offsetAt(resolveZone(zoneName), t),
  };
})
