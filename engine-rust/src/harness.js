// The harness of the process engine (contract version 1). The engine evaluates this file once per
// run, before the program, and calls the function with the natives of main.rs and the run inputs.
//
// It installs the globals of the profile (SPEC section 13), the tools object (section 4), the
// console (section 10), the pinned clock and seeded random (section 9), and gives main.rs the
// functions that start the program, settle tool calls and check the end of the run (section 6).
//
// Every built-in that the harness uses after the program starts is captured here first, and the
// code does not call a method that the program can replace (no spread, no array destructuring,
// no for...of, no prototype method of a value).
(function (native, cfg) {
  'use strict';
  const G = globalThis;
  const P = cfg.profile;
  const { defineProperty, getOwnPropertyDescriptor, getOwnPropertyNames, getPrototypeOf, freeze, create, hasOwn, keys: keysOf } = Object;
  const ObjectPrototype = Object.prototype;
  const ArrayPrototype = Array.prototype;
  const setPrototypeOf = Object.setPrototypeOf;
  const ObjectCtor = Object;
  const apply = Reflect.apply;
  const construct = Reflect.construct;
  const isArray = Array.isArray;
  const PromiseCtor = Promise;
  const promiseThen = Promise.prototype.then;
  const stringify = JSON.stringify;
  const parse = JSON.parse;
  const ErrorCtor = Error;
  const TypeErrorCtor = TypeError;
  const RangeErrorCtor = RangeError;
  const ReferenceErrorCtor = ReferenceError;
  const EvalErrorCtor = EvalError;
  const InternalErrorCtor = G.InternalError;
  const StringCtor = String;
  const NumberCtor = Number;
  const MapCtor = Map;
  const SetCtor = Set;
  const ArrayCtor = Array;
  const WeakMapCtor = WeakMap;
  const RegExpCtor = RegExp;
  const uncurry = (fn) => (self, a, b, c) => apply(fn, self, [a, b, c]);
  const mapGet = uncurry(Map.prototype.get);
  const mapSet = uncurry(Map.prototype.set);
  const mapDelete = uncurry(Map.prototype.delete);
  const mapValues = Map.prototype.values;
  const mapSizeGet = getOwnPropertyDescriptor(Map.prototype, 'size').get;
  const mapIteratorNext = getPrototypeOf(new Map().values()).next;
  const wmGet = uncurry(WeakMap.prototype.get);
  const wmSet = uncurry(WeakMap.prototype.set);
  const wmHas = uncurry(WeakMap.prototype.has);
  const regexpExec = RegExp.prototype.exec;
  const test = (re, s) => apply(regexpExec, re, [s]) !== null;
  const exec = (re, s) => apply(regexpExec, re, [s]);
  const slice = uncurry(String.prototype.slice);
  const charCodeAt = uncurry(String.prototype.charCodeAt);
  const codePointAt = uncurry(String.prototype.codePointAt);
  const fromCharCode = String.fromCharCode;
  const toLowerCase = String.prototype.toLowerCase;
  const trim = uncurry(String.prototype.trim);
  const toWellFormedNative = String.prototype.toWellFormed;
  const toExponential = uncurry(Number.prototype.toExponential);
  const numberValueOf = Number.prototype.valueOf;
  const bigintValueOf = BigInt.prototype.valueOf;
  const functionToString = Function.prototype.toString;
  const symbolToString = Symbol.prototype.toString;
  const objectToString = Object.prototype.toString;
  const floor = Math.floor;
  const abs = Math.abs;
  const toStringTag = Symbol.toStringTag;
  const toPrimitiveKey = Symbol.toPrimitive;
  const call = native.call;
  const nativeLog = native.log;
  const nativeEnd = native.end;
  const depth = native.depth;
  const fixJson = native.fixJson;
  const isError = native.isError;
  const isPromise = native.isPromise;
  const isProxy = native.isProxy;

  const define = (target, name, value) => defineProperty(target, name, { value, writable: true, enumerable: false, configurable: true });
  const rename = (fn, name, length) => {
    defineProperty(fn, 'name', { value: name, configurable: true });
    if (length !== undefined) defineProperty(fn, 'length', { value: length, configurable: true });
    return fn;
  };
  const message = (key, values) => {
    const text = P.messages[key];
    let out = '';
    for (let i = 0; i < text.length; i++) {
      if (text[i] === '{') {
        let j = i + 1;
        let name = '';
        while (j < text.length && text[j] !== '}') name += text[j++];
        if (values !== undefined && hasOwn(values, name)) {
          out += StringCtor(values[name]);
          i = j;
          continue;
        }
      }
      out += text[i];
    }
    return out;
  };
  const toWellFormed = (s) => {
    if (toWellFormedNative !== undefined) return apply(toWellFormedNative, s, []);
    let out = '';
    for (let i = 0; i < s.length; i++) {
      const c = charCodeAt(s, i);
      if (c >= 0xd800 && c <= 0xdbff && i + 1 < s.length && charCodeAt(s, i + 1) >= 0xdc00 && charCodeAt(s, i + 1) <= 0xdfff) {
        out += s[i] + s[i + 1];
        i++;
      } else out += c >= 0xd800 && c <= 0xdfff ? '�' : s[i];
    }
    return out;
  };
  const indexIn = (list, v) => {
    for (let i = 0; i < list.length; i++) if (list[i] === v) return i;
    return -1;
  };

  // ---- the end of a run from inside the program (rule 7.3) ----
  let ended = false;
  const endRun = (type, text) => {
    if (ended) return;
    ended = true;
    nativeEnd(type, toWellFormed(text));
  };
  const never = () => new PromiseCtor(() => {});

  // ---- source forms (rules 3.2 to 3.5, 3.8) ----
  const KEYWORDS = ['break', 'case', 'catch', 'class', 'const', 'continue', 'debugger', 'default', 'delete', 'do', 'else', 'export', 'extends', 'finally', 'for', 'function', 'if', 'import', 'in', 'instanceof', 'new', 'return', 'super', 'switch', 'this', 'throw', 'try', 'typeof', 'var', 'void', 'while', 'with', 'null', 'true', 'false'];
  const REGEX_AFTER = ['return', 'typeof', 'case', 'do', 'else', 'in', 'instanceof', 'new', 'delete', 'void', 'throw', 'yield', 'await', 'of'];
  const isIdStart = (c) => (c >= 65 && c <= 90) || (c >= 97 && c <= 122) || c === 36 || c === 95 || c === 92 || c > 127;
  const isIdPart = (c) => isIdStart(c) || (c >= 48 && c <= 57);
  const isSpace = (c) => c === 32 || c === 9 || c === 11 || c === 12 || c === 0xa0 || c === 0xfeff || c === 10 || c === 13 || c === 0x2028 || c === 0x2029 || c === 0x1680 || (c >= 0x2000 && c <= 0x200a) || c === 0x202f || c === 0x205f || c === 0x3000;
  const PUNCT = ['>>>=', '...', '===', '!==', '**=', '<<=', '>>=', '>>>', '&&=', '||=', '??=', '=>', '==', '!=', '<=', '>=', '&&', '||', '??', '?.', '++', '--', '+=', '-=', '*=', '/=', '%=', '&=', '|=', '^=', '<<', '>>', '**'];
  // Tokens of a source: { t: 'name' | 'num' | 'str' | 'tmpl' | 'regex' | 'punct' | 'priv', v, s, e }.
  // Returns null when the source holds something that it does not know; the caller then works
  // without tokens. Comments are skipped.
  const tokenize = (src) => {
    const out = [];
    const braces = [];
    let i = 0;
    const n = src.length;
    const regexAllowed = () => {
      const last = out[out.length - 1];
      if (last === undefined) return true;
      if (last.t === 'num' || last.t === 'str' || last.t === 'regex' || last.t === 'priv') return false;
      if (last.t === 'tmpl') return last.v[last.v.length - 1] !== '`';
      if (last.t === 'name') return indexIn(REGEX_AFTER, last.v) >= 0 || (indexIn(KEYWORDS, last.v) >= 0 && last.v !== 'this' && last.v !== 'super' && last.v !== 'null' && last.v !== 'true' && last.v !== 'false');
      return last.v !== ')' && last.v !== ']' && last.v !== '}' && last.v !== '++' && last.v !== '--';
    };
    // From a ` or a } that closes a substitution, to the next ${ or the closing `.
    const template = (start) => {
      let j = start + 1;
      while (j < n) {
        const c = src[j];
        if (c === '\\') {
          j += 2;
          continue;
        }
        if (c === '`') return { end: j + 1, open: false };
        if (c === '$' && src[j + 1] === '{') return { end: j + 2, open: true };
        j++;
      }
      return null;
    };
    while (i < n) {
      const c = charCodeAt(src, i);
      if (isSpace(c)) {
        i++;
        continue;
      }
      if (c === 47 && src[i + 1] === '/') {
        while (i < n && src[i] !== '\n' && src[i] !== '\r' && src[i] !== ' ' && src[i] !== ' ') i++;
        continue;
      }
      // Annex B.1.1 (a script): `<!--` starts a line comment, and so does `-->` at the start of a
      // line (after white space and comments only).
      const html = c === 60 && slice(src, i, i + 4) === '<!--';
      const htmlClose = c === 45 && slice(src, i, i + 3) === '-->' && (out.length === 0 || newlineBetween(src, out[out.length - 1].e, i));
      if (html || htmlClose) {
        while (i < n && src[i] !== '\n' && src[i] !== '\r' && src[i] !== '\u2028' && src[i] !== '\u2029') i++;
        continue;
      }
      if (c === 47 && src[i + 1] === '*') {
        let j = i + 2;
        while (j < n && !(src[j] === '*' && src[j + 1] === '/')) j++;
        if (j >= n) return null;
        i = j + 2;
        continue;
      }
      const s = i;
      if (isIdStart(c) || c === 35) {
        if (c === 92) return null;
        i++;
        while (i < n && isIdPart(charCodeAt(src, i))) {
          if (charCodeAt(src, i) === 92) return null;
          i++;
        }
        out[out.length] = { t: c === 35 ? 'priv' : 'name', v: slice(src, s, i), s, e: i };
        continue;
      }
      if ((c >= 48 && c <= 57) || (c === 46 && charCodeAt(src, i + 1) >= 48 && charCodeAt(src, i + 1) <= 57)) {
        i++;
        while (i < n) {
          const d = charCodeAt(src, i);
          if (isIdPart(d) || d === 46) {
            i++;
            continue;
          }
          if ((d === 43 || d === 45) && (src[i - 1] === 'e' || src[i - 1] === 'E') && !(src[s] === '0' && (src[s + 1] === 'x' || src[s + 1] === 'X'))) {
            i++;
            continue;
          }
          break;
        }
        out[out.length] = { t: 'num', v: slice(src, s, i), s, e: i };
        continue;
      }
      if (c === 34 || c === 39) {
        let j = i + 1;
        while (j < n && src[j] !== src[i]) {
          if (src[j] === '\\') j++;
          else if (src[j] === '\n' || src[j] === '\r') return null;
          j++;
        }
        if (j >= n) return null;
        i = j + 1;
        out[out.length] = { t: 'str', v: slice(src, s, i), s, e: i };
        continue;
      }
      if (c === 96 || (c === 125 && braces.length > 0 && braces[braces.length - 1] === 'tmpl')) {
        if (c === 125) braces.length--;
        const r = template(i);
        if (r === null) return null;
        if (r.open) braces[braces.length] = 'tmpl';
        i = r.end;
        out[out.length] = { t: 'tmpl', v: slice(src, s, i), s, e: i };
        continue;
      }
      if (c === 47 && regexAllowed()) {
        let j = i + 1;
        let cls = false;
        while (j < n) {
          const d = src[j];
          if (d === '\\') {
            j += 2;
            continue;
          }
          if (d === '\n' || d === '\r') return null;
          if (d === '[') cls = true;
          else if (d === ']') cls = false;
          else if (d === '/' && !cls) break;
          j++;
        }
        if (j >= n) return null;
        j++;
        while (j < n && isIdPart(charCodeAt(src, j))) j++;
        i = j;
        out[out.length] = { t: 'regex', v: slice(src, s, i), s, e: i };
        continue;
      }
      let p = null;
      for (let k = 0; k < PUNCT.length; k++) {
        const q = PUNCT[k];
        if (slice(src, i, i + q.length) === q) {
          p = q;
          break;
        }
      }
      if (p === '?.' && charCodeAt(src, i + 2) >= 48 && charCodeAt(src, i + 2) <= 57) p = null;
      if (p === null) p = src[i];
      if (p === '{') braces[braces.length] = '{';
      else if (p === '}' && braces.length > 0) braces.length--;
      i += p.length;
      out[out.length] = { t: 'punct', v: p, s, e: i };
    }
    return out;
  };
  const OPEN = ['(', '[', '{'];
  const CLOSE = [')', ']', '}'];
  // The index of the token that closes the bracket at `from`, or -1.
  const matching = (tokens, from, last) => {
    let d = 0;
    for (let i = from; i <= last; i++) {
      const v = tokens[i].t === 'punct' ? tokens[i].v : '';
      if (indexIn(OPEN, v) >= 0) d++;
      else if (indexIn(CLOSE, v) >= 0 && --d === 0) return i;
    }
    return -1;
  };
  const newlineBetween = (src, a, b) => {
    for (let i = a; i < b; i++) {
      const c = src[i];
      if (c === '\n' || c === '\r' || c === ' ' || c === ' ') return true;
    }
    return false;
  };
  const blank = (src, list) => {
    let out = src;
    for (let k = 0; k < list.length; k++) {
      const t = list[k];
      let spaces = '';
      for (let i = t.s; i < t.e; i++) spaces += ' ';
      out = slice(out, 0, t.s) + spaces + slice(out, t.e);
    }
    return out;
  };
  const isPunct = (t, v) => t !== undefined && t.t === 'punct' && t.v === v;
  const isName = (t, v) => t !== undefined && t.t === 'name' && t.v === v;
  const form2Text = (body) => `'use strict';(function () { return (\n${body}\n); })`;
  const form1Text = (source) => `'use strict';(async function () {\n${source}\n})`;
  // Rule 3.4 on tokens: the form 2 text, or null for form 1.
  const detectForm = (src, tokens) => {
    if (tokens === null || tokens.length === 0) return null;
    let first = 0;
    let last = tokens.length - 1;
    const blanks = [];
    if (isPunct(tokens[last], ';')) {
      blanks[blanks.length] = tokens[last];
      last--;
    }
    if (last > first && isPunct(tokens[first], '(') && isPunct(tokens[last], ')') && matching(tokens, first, last) === last) {
      blanks[blanks.length] = tokens[first];
      blanks[blanks.length] = tokens[last];
      first++;
      last--;
    }
    if (last < first || !isName(tokens[first], 'async')) return null;
    let k = first + 1;
    const arrow = isPunct(tokens[k], '(');
    if (!arrow) {
      if (!isName(tokens[k], 'function') || newlineBetween(src, tokens[first].e, tokens[k].s)) return null;
      k++;
    } else if (newlineBetween(src, tokens[first].e, tokens[k].s)) return null;
    if (!isPunct(tokens[k], '(') || !isPunct(tokens[k + 1], ')')) return null;
    k += 2;
    if (arrow) {
      if (!isPunct(tokens[k], '=>') || newlineBetween(src, tokens[k - 1].e, tokens[k].s)) return null;
      k++;
      if (k > last) return null;
      if (isPunct(tokens[k], '{')) {
        if (matching(tokens, k, last) !== last) return null;
      } else {
        let d = 0;
        for (let i = k; i <= last; i++) {
          const v = tokens[i].t === 'punct' ? tokens[i].v : '';
          if (indexIn(OPEN, v) >= 0) d++;
          else if (indexIn(CLOSE, v) >= 0) d--;
          else if ((v === ',' || v === ';') && d === 0) return null;
        }
      }
    } else if (!isPunct(tokens[k], '{') || matching(tokens, k, last) !== last) return null;
    const text = form2Text(blank(src, blanks));
    return native.compiles(text) ? text : null;
  };
  // Rule 3.8: an import or export declaration, or import.meta, in a source that does not parse.
  const moduleKeyword = (tokens) => {
    if (tokens === null) return null;
    for (let i = 0; i < tokens.length; i++) {
      const t = tokens[i];
      if (t.t !== 'name' || (t.v !== 'import' && t.v !== 'export')) continue;
      const previous = tokens[i - 1];
      if (previous !== undefined && (isPunct(previous, '.') || isPunct(previous, '?.'))) continue;
      const next = tokens[i + 1];
      if (next === undefined) continue;
      const plainName = next.t === 'name' && indexIn(KEYWORDS, next.v) < 0;
      if (t.v === 'import' && (plainName || next.t === 'str' || isPunct(next, '{') || isPunct(next, '*') || isPunct(next, '.'))) return 'import';
      if (t.v === 'export' && (plainName || isPunct(next, '{') || isPunct(next, '*') || (next.t === 'name' && indexIn(['default', 'var', 'const', 'function', 'class'], next.v) >= 0))) return 'export';
    }
    return null;
  };
  // Rule 3.7: 1-based positions in the source. The wrapper puts the source after line 1.
  const sourceLines = (src) => {
    let count = 1;
    let lastStart = 0;
    for (let i = 0; i < src.length; i++) {
      const c = src[i];
      if (c === '\r' && src[i + 1] === '\n') {
        i++;
        count++;
        lastStart = i + 1;
      } else if (c === '\n' || c === '\r' || c === ' ' || c === ' ') {
        count++;
        lastStart = i + 1;
      }
    }
    return { count, lastLength: src.length - lastStart };
  };
  const POSITION = /program\.js:(\d+)(?::(\d+))?/;
  const WRAPPER_TOKEN = /^SyntaxError: (?:unexpected token|expecting )/i;
  const positionOf = (e) => {
    try {
      if (!isError(e)) return { line: null, column: null };
      const stack = e.stack;
      if (typeof stack !== 'string') return { line: null, column: null };
      const m = exec(POSITION, stack);
      if (m === null) return { line: null, column: null };
      const line = NumberCtor(m[1]) - 1;
      return line > 0 ? { line, column: m[2] === undefined ? null : NumberCtor(m[2]) } : { line: null, column: null };
    } catch {
      return { line: null, column: null };
    }
  };

  let tokens = null;
  let source = '';
  const prepare = (src) => {
    source = src;
    tokens = tokenize(src);
    const text = detectForm(src, tokens);
    if (text !== null) return { text, form: 2 };
    // The source must be a function body on its own: no `}` that leaves the wrapper.
    if (tokens !== null) {
      let d = 0;
      for (let i = 0; i < tokens.length; i++) {
        const v = tokens[i].t === 'punct' ? tokens[i].v : '';
        if (indexIn(OPEN, v) >= 0) d++;
        else if (indexIn(CLOSE, v) >= 0 && --d < 0) {
          const keyword = moduleKeyword(tokens);
          if (keyword !== null) return { error: { ok: false, type: 'unsupported', message: message('module', { what: keyword }), line: null, column: null } };
          const before = sourceLines(slice(src, 0, tokens[i].s));
          return { error: { ok: false, type: 'syntax', message: `SyntaxError: Unexpected token '${v}'`, line: before.count, column: before.lastLength + 1 } };
        }
      }
    }
    return { text: form1Text(src), form: 1 };
  };
  const compileError = (e) => {
    const keyword = moduleKeyword(tokens);
    if (keyword !== null) return { ok: false, type: 'unsupported', message: message('module', { what: keyword }), line: null, column: null };
    let text = 'SyntaxError';
    try {
      text = `SyntaxError: ${StringCtor(isError(e) ? e.message : e)}`;
    } catch {
      // keep the name only
    }
    const pos = positionOf(e);
    let line = pos.line;
    let column = pos.column;
    const lines = sourceLines(source);
    if (line !== null && line > lines.count) {
      line = lines.count;
      column = lines.lastLength + 1;
      // The parser met a token of the wrapper after the source: the source ended too early. Say
      // so as V8 and the other runners do, not with the ) or } of the wrapper. An unterminated
      // string, template, comment or regexp keeps its own text (the tokenizer gives null, or
      // the text is not about a token).
      if (tokens !== null && exec(WRAPPER_TOKEN, text) !== null) text = 'SyntaxError: Unexpected end of input';
    }
    return { ok: false, type: 'syntax', message: toWellFormed(text), line, column };
  };

  // ---- globals (rules 13.4 and 13.5) ----
  const absent = (name) => {
    const advice = hasOwn(P.absentAdvice, name) ? P.absentAdvice[name] : undefined;
    const text = message('absent', { name }) + (advice ? ` ${advice}` : '');
    endRun('unsupported', text);
    throw new ReferenceErrorCtor(text);
  };
  const ORDER = [];
  for (let i = 0; i < P.globals.length; i++) if (P.globals[i] !== 'tools' && P.globals[i] !== 'structuredClone') ORDER[ORDER.length] = P.globals[i];
  for (let i = 0; i < P.absentGlobals.length; i++) ORDER[ORDER.length] = P.absentGlobals[i];
  ORDER[ORDER.length] = 'tools';
  ORDER[ORDER.length] = 'structuredClone';
  // QuickJS has these, but their outcome depends on when the collector runs (rule 13.3).
  const UNSUPPORTED_GLOBALS = ['WeakRef', 'FinalizationRegistry'];
  const accessor = (name) => {
    const access = function () { return absent(name); };
    defineProperty(G, name, { get: access, set: access, enumerable: false, configurable: false });
  };

  const dateGetTime = Date.prototype.getTime;
  const isDate = (v) => {
    try {
      apply(dateGetTime, v, []);
      return true;
    } catch {
      return false;
    }
  };

  // Rule 7.6.
  const safeString = (v) => {
    try {
      return StringCtor(v);
    } catch {
      return apply(objectToString, v, []);
    }
  };
  const errorText = (e) => {
    try {
      if (isError(e)) {
        const n = StringCtor(e.name);
        const m = StringCtor(e.message);
        return m === '' ? n : n === '' ? m : `${n}: ${m}`;
      }
    } catch {
      // A name or message that throws: the text of another value.
    }
    let json;
    try {
      json = stringify(e);
    } catch {
      json = undefined;
    }
    return `Uncaught ${json === undefined ? safeString(e) : fixJson(json)}`;
  };
  // Rule 7.4: the engine errors, by their V8 text, as the reference finds them. The patched QuickJS
  // (vendor/rquickjs-sys/CODEMODE.md) throws these RangeErrors with the V8 text. A program that
  // throws a RangeError with its own text is a program error. An InternalError of QuickJS is
  // uncatchable (a fault of the engine, for example "out of memory in regexp execution").
  const STACK_OVERFLOW = 'Maximum call stack size exceeded';
  const ENGINE_LIMITS = [STACK_OVERFLOW, 'Invalid string length', 'Invalid array length'];
  const engineLimitText = (e) => {
    try {
      if (!isError(e)) return null;
      if (InternalErrorCtor !== undefined && e instanceof InternalErrorCtor) return errorText(e);
      if (e.name !== 'RangeError') return null;
      const m = e.message;
      return indexIn(ENGINE_LIMITS, m) >= 0 ? `RangeError: ${m}` : null;
    } catch {
      return null;
    }
  };
  const toolErrors = new WeakMapCtor();
  const programError = (e, prefix) => {
    if (typeof e === 'object' && e !== null && wmHas(toolErrors, e)) return { ok: false, type: 'tool', message: toWellFormed(prefix + wmGet(toolErrors, e)), line: null, column: null };
    const limit = engineLimitText(e);
    if (limit !== null) return { ok: false, type: 'limit', message: message('limitEngine', { text: limit }), line: null, column: null };
    const pos = prefix === '' ? positionOf(e) : { line: null, column: null };
    return { ok: false, type: 'runtime', message: toWellFormed(prefix + errorText(e)), line: pos.line, column: pos.column };
  };

  // Section 10.
  const logPart = (v) => {
    switch (typeof v) {
      case 'string': return v;
      case 'number': case 'boolean': case 'bigint': return StringCtor(v);
      case 'symbol': return apply(symbolToString, v, []);
      case 'undefined': return 'undefined';
      case 'function': return '[Function]';
      default: break;
    }
    if (isError(v)) return errorText(v);
    let json;
    try {
      json = stringify(v);
    } catch {
      json = undefined;
    }
    if (ended) return null;
    if (json === undefined) return safeString(v);
    if (depth(json) > P.maxDepth) {
      endRun('limit', message('limitDepth'));
      return null;
    }
    return fixJson(json);
  };
  const log = (args) => {
    if (ended) return undefined;
    let line = '';
    for (let i = 0; i < args.length; i++) {
      let part;
      try {
        part = logPart(args[i]);
      } catch {
        part = ended ? null : '[object Object]';
      }
      if (part === null) return undefined;
      line += (i === 0 ? '' : ' ') + part;
    }
    if (!ended) nativeLog(toWellFormed(line));
    return undefined;
  };

  // Rule 4.3.
  const kindOf = (v) => {
    if (v === null) return 'null';
    if (isArray(v)) return 'array';
    if (typeof v !== 'object' && typeof v !== 'function') return typeof v;
    try {
      const c = v.constructor;
      if (typeof c === 'function' && typeof c.name === 'string' && c.name !== '') return c.name;
    } catch {
      // A constructor that throws: object.
    }
    return 'object';
  };
  const jsonKind = (json) => {
    if (json === undefined) return 'undefined';
    if (json === 'null') return 'null';
    if (json[0] === '[') return 'array';
    if (json[0] === '"') return 'string';
    if (json === 'true' || json === 'false') return 'boolean';
    return 'number';
  };
  const isPlain = (v) => {
    if (typeof v !== 'object' || v === null || isArray(v)) return false;
    const proto = getPrototypeOf(v);
    return proto === null || proto === ObjectPrototype;
  };
  // Rule 5.5: JSON.stringify of a value that nests too deep ends in a stack overflow. Only that
  // RangeError counts; a RangeError of a toJSON method is the program's.
  const isStackOverflow = (e) => {
    try {
      return isError(e) && e instanceof RangeErrorCtor && e.message === STACK_OVERFLOW;
    } catch {
      return false;
    }
  };

  const pending = new MapCtor();
  const toolCall = (name, count, arg) => {
    if (ended) return never();
    if (count > 0 && arg !== undefined && !isPlain(arg)) throw new TypeErrorCtor(message('arguments', { name, kind: kindOf(arg) }));
    let json = '{}';
    if (count > 0 && arg !== undefined) {
      try {
        json = stringify(arg);
      } catch (e) {
        if (ended) return never();
        if (isStackOverflow(e)) {
          endRun('limit', message('limitDepth'));
          return never();
        }
        throw e;
      }
      if (ended) return never();
      if (json === undefined || json[0] !== '{') throw new TypeErrorCtor(message('arguments', { name, kind: jsonKind(json) }));
      if (depth(json) > P.maxDepth) {
        endRun('limit', message('limitDepth'));
        return never();
      }
    }
    const id = call(name, json);
    if (id < 0) {
      ended = true;
      return never();
    }
    return new PromiseCtor((resolveCall, rejectCall) => {
      mapSet(pending, id, { resolveCall, rejectCall });
    });
  };

  // ---- install the profile ----
  // Rule 13.4: delete every other own global of the engine.
  {
    const own = getOwnPropertyNames(G);
    for (let i = 0; i < own.length; i++) if (indexIn(ORDER, own[i]) < 0) delete G[own[i]];
  }

  // Rule 4.1: a frozen object with a null prototype, one function per definition.
  const tools = create(null);
  for (let i = 0; i < cfg.names.length; i++) {
    const name = cfg.names[i];
    const fn = { [name](...args) { return toolCall(name, args.length, args[0]); } }[name];
    defineProperty(tools, name, { value: fn, writable: false, enumerable: true, configurable: false });
  }
  freeze(tools);

  // Section 10: five console methods.
  const consoleObject = {
    log(...args) { log(args); },
    info(...args) { log(args); },
    debug(...args) { log(args); },
    warn(...args) { log(args); },
    error(...args) { log(args); },
  };

  // Rule 13.6: code from strings. The global Function stays for instanceof.
  const codeFromString = (what) => {
    const text = message('codeFromString', { what });
    endRun('unsupported', text);
    throw new EvalErrorCtor(text);
  };
  const blocked = (label) => rename(function () { return codeFromString(label); }, label, 1);
  const FunctionPrototype = Function.prototype;
  const FunctionCtor = blocked('Function');
  FunctionCtor.prototype = FunctionPrototype;
  define(FunctionPrototype, 'constructor', FunctionCtor);
  const samples = [[async function () {}, 'AsyncFunction'], [function* () {}, 'GeneratorFunction'], [async function* () {}, 'AsyncGeneratorFunction']];
  for (let i = 0; i < samples.length; i++) {
    const proto = getPrototypeOf(samples[i][0]);
    const ctor = blocked(samples[i][1]);
    ctor.prototype = proto;
    defineProperty(proto, 'constructor', { value: ctor, writable: false, enumerable: false, configurable: true });
  }

  // Rules 9.1, 9.4 and 13.7: the pinned clock, UTC texts and the accepted date texts.
  const nowMs = cfg.nowMs;
  const RealDate = Date;
  const DatePrototype = Date.prototype;
  const dateToString = DatePrototype.toString;
  const dateToTimeString = DatePrototype.toTimeString;
  const dateUTC = Date.UTC;
  const dateSetUTCFullYear = DatePrototype.setUTCFullYear;
  const dateGetters = {
    year: DatePrototype.getUTCFullYear, month: DatePrototype.getUTCMonth, day: DatePrototype.getUTCDate, hour: DatePrototype.getUTCHours,
    minute: DatePrototype.getUTCMinutes, second: DatePrototype.getUTCSeconds, weekday: DatePrototype.getUTCDay,
  };
  const ZONE_SUFFIX = ' (Coordinated Universal Time)';
  const withZoneName = (text) => (slice(text, text.length - 8) === 'GMT+0000' ? text + ZONE_SUFFIX : text);
  // Rule 13.7: the accepted forms, and noDigit: a text with no ASCII digit is NaN, not parsed.
  const DATE_PATTERNS = [];
  let NO_DIGIT = null;
  {
    const names = keysOf(P.datePatterns);
    for (let i = 0; i < names.length; i++) {
      const re = new RegExpCtor(P.datePatterns[names[i]]);
      if (names[i] === 'noDigit') NO_DIGIT = re;
      else DATE_PATTERNS[DATE_PATTERNS.length] = re;
    }
  }
  // <date-parser> engine-rust/tests/date-diff.mjs runs this part in node against Date.parse.
  const MONTHS = { Jan: 1, Feb: 2, Mar: 3, Apr: 4, May: 5, Jun: 6, Jul: 7, Aug: 8, Sep: 9, Oct: 10, Nov: 11, Dec: 12 };
  const ISO = /^(?:([+-]\d{6})|(\d{4}))(?:-(\d{2})(?:-(\d{2}))?)?(?:([T ])(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?(Z|([+-])(\d{2})(:?)(\d{2}))?)?$/;
  const RFC = /^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (\d{1,2}) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) (\d{4}) (\d{2}):(\d{2}):(\d{2}) (?:GMT|([+-])(\d{2})(\d{2}))$/;
  const TOSTRING = /^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) (\d{2}) (-?\d{4,6}) (\d{2}):(\d{2}):(\d{2}) GMT([+-])(\d{2})(\d{2})(?: \([^()]+\))?$/;
  const DAY = 86400000;
  const daysIn = (y, m) => (m === 2 ? ((y % 4 === 0 && y % 100 !== 0) || y % 400 === 0 ? 29 : 28) : (m === 4 || m === 6 || m === 9 || m === 11 ? 30 : 31));
  const dayNumber = (y, m, d) => {
    const yy = m <= 2 ? y - 1 : y;
    const era = floor(yy / 400);
    const yoe = yy - era * 400;
    const mp = (m + 9) % 12;
    const doy = floor((153 * mp + 2) / 5) + d - 1;
    return era * 146097 + yoe * 365 + floor(yoe / 4) - floor(yoe / 100) + doy - 719468;
  };
  const makeTime = (y, m, d, h, mi, s, ms, offsetMin) => {
    const t = (dayNumber(y, m, 1) + d - 1) * DAY + h * 3600000 + mi * 60000 + s * 1000 + ms - offsetMin * 60000;
    return t > 8.64e15 || t < -8.64e15 ? NaN : t;
  };
  // The node 26 value of a text in an accepted form (rule 13.7): a number, NaN, or undefined
  // where V8's legacy parser reads the text in a way that this parser does not copy (tests:
  // engine-rust/tests/date-diff.mjs).
  const parseIso = (m) => {
    const ext = m[1] !== undefined;
    if (ext && m[1] === '-000000') return NaN;
    const y = NumberCtor(ext ? m[1] : m[2]);
    const mo = m[3] === undefined ? 1 : NumberCtor(m[3]);
    const d = m[4] === undefined ? 1 : NumberCtor(m[4]);
    const sep = m[5];
    const h = sep === undefined ? 0 : NumberCtor(m[6]);
    const mi = sep === undefined ? 0 : NumberCtor(m[7]);
    const sec = m[8] === undefined ? 0 : NumberCtor(m[8]);
    const frac = m[9];
    const ms = frac === undefined ? 0 : NumberCtor(slice(`${frac}00`, 0, 3));
    let off = 0;
    const colon = m[13] === ':';
    if (m[10] !== undefined && m[10] !== 'Z') {
      const oh = NumberCtor(m[12]);
      const om = NumberCtor(m[14]);
      if (oh > 23 || om > 59) return sep === 'T' ? NaN : undefined;
      off = (m[11] === '-' ? -1 : 1) * (oh * 60 + om);
    }
    if (mo < 1 || mo > 12 || d < 1 || d > 31) return NaN;
    if (mi > 59 || sec > 59) return NaN;
    if (h > 24 || (h === 24 && (mi !== 0 || sec !== 0 || ms !== 0))) return NaN;
    const legacy = sep === ' ' || d > daysIn(y, mo) || (frac !== undefined && frac.length > 3) || (m[10] !== undefined && m[10] !== 'Z' && !colon);
    if (legacy && y > -100 && y < 100) return undefined;
    return makeTime(y, mo, d, h, mi, sec, ms, off);
  };
  const legacyTime = (d, mo, y, h, mi, sec, off) => {
    if (y < 100) return undefined;
    if (d < 1 || d > 31) return NaN;
    if (sec > 59) return undefined;
    if (mi > 59 || h > 24 || (h === 24 && (mi !== 0 || sec !== 0))) return NaN;
    return makeTime(y, mo, d, h, mi, sec, 0, off);
  };
  const parseDateText = (s) => {
    let m = exec(ISO, s);
    if (m !== null) {
      const v = parseIso(m);
      if (v !== v && m[2] !== undefined && NumberCtor(m[2]) < 100) return undefined;
      return v;
    }
    m = exec(RFC, s);
    if (m !== null) {
      const off = m[7] === undefined ? 0 : (m[7] === '-' ? -1 : 1) * (NumberCtor(m[8]) * 60 + NumberCtor(m[9]));
      return legacyTime(NumberCtor(m[1]), MONTHS[m[2]], NumberCtor(m[3]), NumberCtor(m[4]), NumberCtor(m[5]), NumberCtor(m[6]), off);
    }
    m = exec(TOSTRING, s);
    if (m !== null) {
      if (m[3][0] === '-') return NaN;
      const off = (m[7] === '-' ? -1 : 1) * (NumberCtor(m[8]) * 60 + NumberCtor(m[9]));
      return legacyTime(NumberCtor(m[2]), MONTHS[m[1]], NumberCtor(m[3]), NumberCtor(m[4]), NumberCtor(m[5]), NumberCtor(m[6]), off);
    }
    return undefined;
  };
  // </date-parser>
  const dateText = (text) => {
    if (test(NO_DIGIT, text)) return NaN;
    let accepted = false;
    for (let i = 0; i < DATE_PATTERNS.length; i++) if (test(DATE_PATTERNS[i], text)) accepted = true;
    const value = accepted ? parseDateText(text) : undefined;
    if (value !== undefined) return value;
    let shown = '';
    for (let i = 0, count = 0; i < text.length && count < 40; i++, count++) {
      shown += codePointAt(text, i) > 0xffff ? text[i] + text[++i] : text[i];
    }
    const out = message('date', { text: shown });
    endRun('unsupported', out);
    throw new RangeErrorCtor(out);
  };
  // ToPrimitive(value, default), as the Date constructor does it for one argument that is not a Date.
  const isObject = (v) => (typeof v === 'object' && v !== null) || typeof v === 'function';
  const toPrimitive = (v) => {
    const exotic = v[toPrimitiveKey];
    if (exotic !== undefined && exotic !== null) {
      if (typeof exotic !== 'function') throw new TypeErrorCtor('Symbol.toPrimitive is not a function');
      const r = apply(exotic, v, ['default']);
      if (isObject(r)) throw new TypeErrorCtor('Cannot convert object to primitive value');
      return r;
    }
    const valueOfMethod = v.valueOf;
    if (typeof valueOfMethod === 'function') {
      const r = apply(valueOfMethod, v, []);
      if (!isObject(r)) return r;
    }
    const toStringMethod = v.toString;
    if (typeof toStringMethod === 'function') {
      const r = apply(toStringMethod, v, []);
      if (!isObject(r)) return r;
    }
    throw new TypeErrorCtor('Cannot convert object to primitive value');
  };
  const PinnedDate = function Date(...args) {
    if (new.target === undefined) return withZoneName(apply(dateToString, construct(RealDate, [nowMs]), []));
    if (args.length === 0) return construct(RealDate, [nowMs], new.target);
    if (args.length === 1) {
      let value = args[0];
      if (isObject(value) && !isDate(value)) value = toPrimitive(value);
      if (typeof value === 'string') value = dateText(value);
      return construct(RealDate, [value], new.target);
    }
    return construct(RealDate, args, new.target);
  };
  rename(PinnedDate, 'Date', 7);
  PinnedDate.prototype = DatePrototype;
  define(DatePrototype, 'constructor', PinnedDate);
  define(PinnedDate, 'now', { now() { return nowMs; } }.now);
  define(PinnedDate, 'parse', { parse(text) { return dateText(`${text}`); } }.parse);
  define(PinnedDate, 'UTC', dateUTC);
  define(DatePrototype, 'toString', { toString() { return withZoneName(apply(dateToString, this, [])); } }.toString);
  define(DatePrototype, 'toTimeString', { toTimeString() { return withZoneName(apply(dateToTimeString, this, [])); } }.toTimeString);

  // Rule 9.2: xorshift32.
  let state = (cfg.seed >>> 0) || 0x2545F491;
  define(Math, 'random', { random() {
    state ^= state << 13; state >>>= 0;
    state ^= state >>> 17;
    state ^= state << 5; state >>>= 0;
    return state / 4294967296;
  } }.random);

  // Rule 13.9: locales, and the Intl subset (intl.js), loaded at first use.
  const checkLocales = (locales) => {
    if (locales === undefined) return;
    const list = isArray(locales) ? locales : [locales];
    for (let i = 0; i < list.length; i++) {
      const item = list[i];
      if (typeof item !== 'string' && (typeof item !== 'object' || item === null)) continue;
      const tag = StringCtor(item);
      const lower = apply(toLowerCase, tag, []);
      let known = false;
      for (let k = 0; k < P.locales.length; k++) if (apply(toLowerCase, P.locales[k], []) === lower) known = true;
      if (!known) {
        const out = message('locale', { locale: tag });
        endRun('unsupported', out);
        throw new RangeErrorCtor(out);
      }
    }
  };
  const unsupported = (text) => {
    endRun('unsupported', text);
    throw new RangeErrorCtor(text);
  };
  const scratchDate = construct(RealDate, [0]);
  let intl = null;
  const loadIntl = () => {
    if (intl !== null) return intl;
    const make = native.loadIntl();
    intl = make({
      apply, hasOwn, defineProperty, create, isArray, floor, abs, parse, StringCtor, NumberCtor, ObjectCtor, ObjectPrototype,
      slice, charCodeAt, fromCharCode, toExponential, trim, test, WeakMapCtor, wmGet, wmSet, TypeErrorCtor, RangeErrorCtor, toStringTag, nowMs, unsupported,
      utc: (y, m, d) => {
        apply(dateSetUTCFullYear, scratchDate, [y, m, d]);
        const t = apply(dateGetTime, scratchDate, []);
        return t - ((t % DAY) + DAY) % DAY;
      },
      yearOf: (t) => apply(dateGetters.year, construct(RealDate, [t]), []),
      fields: (t) => {
        const d = construct(RealDate, [t]);
        return {
          year: apply(dateGetters.year, d, []), month: apply(dateGetters.month, d, []), day: apply(dateGetters.day, d, []), hour: apply(dateGetters.hour, d, []),
          minute: apply(dateGetters.minute, d, []), second: apply(dateGetters.second, d, []), weekday: apply(dateGetters.weekday, d, []),
        };
      },
    }, native.intlData());
    return intl;
  };
  const localeMethod = (proto, name, index, fn, length) => {
    const method = { [name](...args) { checkLocales(args[index]); return apply(fn, this, args); } }[name];
    rename(method, name, length);
    define(proto, name, method);
  };
  localeMethod(DatePrototype, 'toLocaleString', 0, function (locales, options) { return loadIntl().dateToLocaleString(apply(dateGetTime, this, []), locales, options); }, 0);
  localeMethod(DatePrototype, 'toLocaleDateString', 0, function (locales, options) { return loadIntl().dateToLocaleDateString(apply(dateGetTime, this, []), locales, options); }, 0);
  localeMethod(DatePrototype, 'toLocaleTimeString', 0, function (locales, options) { return loadIntl().dateToLocaleTimeString(apply(dateGetTime, this, []), locales, options); }, 0);
  localeMethod(Number.prototype, 'toLocaleString', 0, function (locales, options) { return loadIntl().numberToLocaleString(apply(numberValueOf, this, []), locales, options); }, 0);
  localeMethod(BigInt.prototype, 'toLocaleString', 0, function (locales, options) { return loadIntl().numberToLocaleString(apply(bigintValueOf, this, []), locales, options); }, 0);
  localeMethod(String.prototype, 'localeCompare', 1, function (that, locales, options) {
    if (this === null || this === undefined) throw new TypeErrorCtor('String.prototype.localeCompare called on null or undefined');
    return loadIntl().localeCompare(StringCtor(this), StringCtor(that), locales, options);
  }, 1);
  {
    const upper = String.prototype.toLocaleUpperCase;
    const lower = String.prototype.toLocaleLowerCase;
    localeMethod(String.prototype, 'toLocaleUpperCase', 0, function () { return apply(upper, this, []); }, 0);
    localeMethod(String.prototype, 'toLocaleLowerCase', 0, function () { return apply(lower, this, []); }, 0);
  }
  // Array and typed array toLocaleString pass the locales and options to each element, as V8 does.
  const elementsToLocale = function (locales, options) {
    const o = ObjectCtor(this);
    const n = o.length >>> 0;
    let out = '';
    for (let i = 0; i < n; i++) {
      if (i > 0) out += ',';
      const v = o[i];
      if (v !== undefined && v !== null) {
        const fn = v.toLocaleString;
        if (typeof fn !== 'function') throw new TypeErrorCtor('toLocaleString is not a function');
        out += StringCtor(apply(fn, v, [locales, options]));
      }
    }
    return out;
  };
  define(Array.prototype, 'toLocaleString', rename(function toLocaleString(locales, options) { return apply(elementsToLocale, this, [locales, options]); }, 'toLocaleString', 0));
  define(getPrototypeOf(Uint8Array.prototype), 'toLocaleString', rename(function toLocaleString(locales, options) { return apply(elementsToLocale, this, [locales, options]); }, 'toLocaleString', 0));

  // structuredClone, as the reference harness does it for the kinds a program has.
  const mapEntries = Map.prototype.entries;
  const setValues = Set.prototype.values;
  const setAdd = Set.prototype.add;
  const mapEntriesNext = getPrototypeOf(new Map().entries()).next;
  const setNext = getPrototypeOf(new Set().values()).next;
  const regexpSource = getOwnPropertyDescriptor(RegExp.prototype, 'source').get;
  const regexpFlags = getOwnPropertyDescriptor(RegExp.prototype, 'flags').get;
  const setSizeGet = getOwnPropertyDescriptor(Set.prototype, 'size').get;
  const bufferSlice = ArrayBuffer.prototype.slice;
  const bufferByteLength = getOwnPropertyDescriptor(ArrayBuffer.prototype, 'byteLength').get;
  const TypedPrototype = getPrototypeOf(Uint8Array.prototype);
  const typedName = getOwnPropertyDescriptor(TypedPrototype, toStringTag).get;
  const typedBuffer = getOwnPropertyDescriptor(TypedPrototype, 'buffer').get;
  const typedOffset = getOwnPropertyDescriptor(TypedPrototype, 'byteOffset').get;
  const typedLength = getOwnPropertyDescriptor(TypedPrototype, 'length').get;
  const viewBuffer = getOwnPropertyDescriptor(DataView.prototype, 'buffer').get;
  const viewOffset = getOwnPropertyDescriptor(DataView.prototype, 'byteOffset').get;
  const viewLength = getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get;
  const weakMapHas = WeakMap.prototype.has;
  const weakSetHas = WeakSet.prototype.has;
  const valueOfs = { Boolean: Boolean.prototype.valueOf, Number: numberValueOf, String: String.prototype.valueOf, BigInt: bigintValueOf, Symbol: Symbol.prototype.valueOf };
  const Views = { Int8Array, Uint8Array, Uint8ClampedArray, Int16Array, Uint16Array, Int32Array, Uint32Array, Float16Array: G.Float16Array, Float32Array, Float64Array, BigInt64Array, BigUint64Array, DataView };
  const ErrorCtors = { Error, EvalError, RangeError, ReferenceError, SyntaxError, TypeError, URIError };
  const RegExpPrototype = RegExp.prototype;
  const brand = (fn, v, args) => {
    try {
      apply(fn, v, args === undefined ? [] : args);
      return true;
    } catch {
      return false;
    }
  };
  const cloneKind = (v) => {
    if (isProxy(v)) return 'Other';
    if (isDate(v)) return 'Date';
    if (v !== RegExpPrototype && brand(regexpSource, v)) return 'RegExp';
    if (brand(mapSizeGet, v)) return 'Map';
    if (brand(setSizeGet, v)) return 'Set';
    if (brand(valueOfs.Boolean, v)) return 'Boolean';
    if (brand(valueOfs.Number, v)) return 'Number';
    if (brand(valueOfs.String, v)) return 'String';
    if (brand(valueOfs.BigInt, v)) return 'BigInt';
    if (isError(v)) return 'Error';
    if (isArray(v)) return 'Array';
    if (brand(bufferByteLength, v)) return 'ArrayBuffer';
    if (brand(typedBuffer, v) || brand(viewBuffer, v)) return 'View';
    if (isPromise(v) || brand(weakMapHas, v, [{}]) || brand(weakSetHas, v, [{}]) || brand(valueOfs.Symbol, v)) return 'Other';
    return 'Object';
  };
  const describe = (v) => {
    if (typeof v === 'function') return apply(functionToString, v, []);
    if (typeof v === 'symbol') return apply(symbolToString, v, []);
    let name = 'Object';
    try {
      const proto = getPrototypeOf(v);
      const c = proto === null ? undefined : proto.constructor;
      if (typeof c === 'function' && typeof c.name === 'string' && c.name !== '') name = c.name;
    } catch {
      // keep Object
    }
    return `#<${name}>`;
  };
  const cloneFailure = (value) => {
    const e = new ErrorCtor(`${describe(value)} could not be cloned.`);
    defineProperty(e, 'name', { value: 'DataCloneError', writable: true, enumerable: false, configurable: true });
    // node throws a DOMException with code 25 (DATA_CLONE_ERR).
    defineProperty(e, 'code', { value: 25, writable: true, enumerable: false, configurable: true });
    throw e;
  };
  let clone = null;
  const cloneInto = (target, value, memo) => {
    const keys = keysOf(value);
    for (let i = 0; i < keys.length; i++) {
      defineProperty(target, keys[i], { value: clone(value[keys[i]], memo), writable: true, enumerable: true, configurable: true });
    }
    return target;
  };
  clone = (value, memo) => {
    if (typeof value === 'symbol' || typeof value === 'function') return cloneFailure(value);
    if (typeof value !== 'object' || value === null) return value;
    const seen = mapGet(memo, value);
    if (seen !== undefined) return seen;
    const kind = cloneKind(value);
    let copy;
    switch (kind) {
      case 'Date': copy = construct(RealDate, [apply(dateGetTime, value, [])]); break;
      case 'RegExp': copy = new RegExpCtor(apply(regexpSource, value, []), apply(regexpFlags, value, [])); break;
      case 'Boolean': case 'Number': case 'String': case 'BigInt': copy = ObjectCtor(apply(valueOfs[kind], value, [])); break;
      case 'Map': {
        copy = new MapCtor();
        mapSet(memo, value, copy);
        const it = apply(mapEntries, value, []);
        for (;;) {
          const step = apply(mapEntriesNext, it, []);
          if (step.done) break;
          mapSet(copy, clone(step.value[0], memo), clone(step.value[1], memo));
        }
        return copy;
      }
      case 'Set': {
        copy = new SetCtor();
        mapSet(memo, value, copy);
        const it = apply(setValues, value, []);
        for (;;) {
          const step = apply(setNext, it, []);
          if (step.done) break;
          apply(setAdd, copy, [clone(step.value, memo)]);
        }
        return copy;
      }
      case 'Array':
        copy = new ArrayCtor(value.length);
        mapSet(memo, value, copy);
        return cloneInto(copy, value, memo);
      case 'Error': {
        const name = value.name;
        const Ctor = typeof name === 'string' && hasOwn(ErrorCtors, name) ? ErrorCtors[name] : ErrorCtor;
        const text = value.message;
        copy = typeof text === 'string' ? new Ctor(text) : new Ctor();
        defineProperty(copy, 'stack', { value: value.stack, writable: true, enumerable: false, configurable: true });
        mapSet(memo, value, copy);
        // node copies an own data property 'cause', not a getter and not an inherited one.
        const cause = getOwnPropertyDescriptor(value, 'cause');
        if (cause !== undefined && hasOwn(cause, 'value')) {
          defineProperty(copy, 'cause', { value: clone(cause.value, memo), writable: true, enumerable: false, configurable: true });
        }
        return copy;
      }
      case 'ArrayBuffer': copy = apply(bufferSlice, value, [0]); break;
      case 'View': {
        const typed = brand(typedBuffer, value);
        const name = typed ? apply(typedName, value, []) : 'DataView';
        const buffer = clone(typed ? apply(typedBuffer, value, []) : apply(viewBuffer, value, []), memo);
        const offset = typed ? apply(typedOffset, value, []) : apply(viewOffset, value, []);
        const length = typed ? apply(typedLength, value, []) : apply(viewLength, value, []);
        copy = new Views[name](buffer, offset, length);
        break;
      }
      case 'Object':
        copy = {};
        mapSet(memo, value, copy);
        return cloneInto(copy, value, memo);
      default:
        return cloneFailure(value);
    }
    mapSet(memo, value, copy);
    return copy;
  };
  const structuredClone = { structuredClone(value) { return clone(value, new MapCtor()); } }.structuredClone;

  // Define the globals in node's order. A name the engine does not have is an accessor that ends
  // the run (rule 13.4); so is an absent name (rule 13.5).
  {
    const values = { console: consoleObject, structuredClone, Function: FunctionCtor, Date: PinnedDate };
    for (let i = 0; i < ORDER.length; i++) {
      const name = ORDER[i];
      if (indexIn(P.absentGlobals, name) >= 0 || indexIn(UNSUPPORTED_GLOBALS, name) >= 0) {
        delete G[name];
        accessor(name);
      } else if (name === 'Intl') {
        // At first use the accessor turns into the data property that node has.
        const get = function () {
          const value = loadIntl().Intl;
          defineProperty(G, 'Intl', { value, writable: true, enumerable: false, configurable: true });
          fitMembers(true);
          return value;
        };
        const set = function (v) { defineProperty(G, 'Intl', { value: v, writable: true, enumerable: false, configurable: true }); };
        delete G.Intl;
        defineProperty(G, 'Intl', { get, set, enumerable: false, configurable: true });
      } else if (name === 'tools') {
        defineProperty(G, 'tools', { value: tools, writable: false, enumerable: false, configurable: false });
      } else if (name === 'input') {
        const parsed = JSON.parse(cfg.inputJson == null ? 'null' : cfg.inputJson);
        const deepFreeze = (v) => {
          if (v !== null && typeof v === 'object') {
            const keys = Object.keys(v);
            for (let i = 0; i < keys.length; i++) deepFreeze(v[keys[i]]);
            freeze(v);
          }
          return v;
        };
        defineProperty(G, 'input', { value: deepFreeze(parsed), writable: false, enumerable: false, configurable: false });
      } else if (hasOwn(values, name)) {
        delete G[name];
        define(G, name, values[name]);
      } else {
        const d = getOwnPropertyDescriptor(G, name);
        if (d === undefined) accessor(name);
        else if (d.configurable) {
          delete G[name];
          defineProperty(G, name, d);
        }
      }
    }
  }

  // Rule 13.4: the global object as in a node 26 context. Its prototype is an object with an own
  // constructor, then Object.prototype; it has no Symbol.toStringTag ("[object Object]").
  {
    delete G[toStringTag];
    const globalProto = create(ObjectPrototype);
    define(globalProto, 'constructor', ObjectCtor);
    setPrototypeOf(G, globalProto);
  }

  // Rule 13.10: Array.prototype.sort and toSorted are the TimSort of V8 14.6
  // (src/third_party/v8/builtins/array-sort.tq, array-to-sorted.tq), with the same calls of the
  // comparison function in the same order. The lists have a null prototype, so a setter that the
  // program puts on Array.prototype or Object.prototype does not see them.
  {
    const MIN_GALLOP_WINS = 7;
    const MAX_SAFE = 9007199254740991;
    const list = () => setPrototypeOf([], null);
    const toLength = (v) => {
      const n = +v;
      if (!(n > 0)) return 0;
      const f = floor(n);
      return f > MAX_SAFE ? MAX_SAFE : f;
    };
    const userCompare = (fn) => (x, y) => {
      const v = +apply(fn, undefined, [x, y]);
      return v !== v ? 0 : v;
    };
    const defaultCompare = (x, y) => {
      const a = `${x}`;
      const b = `${y}`;
      return a < b ? -1 : b < a ? 1 : 0;
    };
    const newState = (a, fn) => ({ a, cmp: fn === undefined ? defaultCompare : userCompare(fn), minGallop: MIN_GALLOP_WINS, runBase: list(), runLength: list(), size: 0, tmp: list() });
    const copy = (src, srcPos, dst, dstPos, length) => {
      if (srcPos < dstPos) {
        for (let i = length - 1; i >= 0; i--) dst[dstPos + i] = src[srcPos + i];
      } else {
        for (let i = 0; i < length; i++) dst[dstPos + i] = src[srcPos + i];
      }
    };
    const binaryInsertionSort = (S, low, startArg, high) => {
      const a = S.a;
      for (let start = low === startArg ? startArg + 1 : startArg; start < high; ++start) {
        let left = low;
        let right = start;
        const pivot = a[right];
        while (left < right) {
          const mid = left + ((right - left) >> 1);
          if (S.cmp(pivot, a[mid]) < 0) right = mid;
          else left = mid + 1;
        }
        for (let p = start; p > left; --p) a[p] = a[p - 1];
        a[left] = pivot;
      }
    };
    const countAndMakeRun = (S, lowArg, high) => {
      const a = S.a;
      const low = lowArg + 1;
      if (low === high) return 1;
      let runLength = 2;
      const elementLow = a[low];
      const descending = S.cmp(elementLow, a[low - 1]) < 0;
      let previous = elementLow;
      for (let idx = low + 1; idx < high; ++idx) {
        const current = a[idx];
        const order = S.cmp(current, previous);
        if (descending ? order >= 0 : order < 0) break;
        previous = current;
        ++runLength;
      }
      if (descending) {
        let l = lowArg;
        let h = lowArg + runLength - 1;
        while (l < h) {
          const t = a[l];
          a[l++] = a[h];
          a[h--] = t;
        }
      }
      return runLength;
    };
    const gallopLeft = (S, array, key, base, length, hint) => {
      let lastOfs = 0;
      let offset = 1;
      if (S.cmp(array[base + hint], key) < 0) {
        const maxOfs = length - hint;
        while (offset < maxOfs) {
          if (S.cmp(array[base + hint + offset], key) >= 0) break;
          lastOfs = offset;
          offset = (offset << 1) + 1;
          if (offset <= 0) offset = maxOfs;
        }
        if (offset > maxOfs) offset = maxOfs;
        lastOfs += hint;
        offset += hint;
      } else {
        const maxOfs = hint + 1;
        while (offset < maxOfs) {
          if (S.cmp(array[base + hint - offset], key) < 0) break;
          lastOfs = offset;
          offset = (offset << 1) + 1;
          if (offset <= 0) offset = maxOfs;
        }
        if (offset > maxOfs) offset = maxOfs;
        const t = lastOfs;
        lastOfs = hint - offset;
        offset = hint - t;
      }
      lastOfs++;
      while (lastOfs < offset) {
        const m = lastOfs + ((offset - lastOfs) >> 1);
        if (S.cmp(array[base + m], key) < 0) lastOfs = m + 1;
        else offset = m;
      }
      return offset;
    };
    const gallopRight = (S, array, key, base, length, hint) => {
      let lastOfs = 0;
      let offset = 1;
      if (S.cmp(key, array[base + hint]) < 0) {
        const maxOfs = hint + 1;
        while (offset < maxOfs) {
          if (S.cmp(key, array[base + hint - offset]) >= 0) break;
          lastOfs = offset;
          offset = (offset << 1) + 1;
          if (offset <= 0) offset = maxOfs;
        }
        if (offset > maxOfs) offset = maxOfs;
        const t = lastOfs;
        lastOfs = hint - offset;
        offset = hint - t;
      } else {
        const maxOfs = length - hint;
        while (offset < maxOfs) {
          if (S.cmp(key, array[base + hint + offset]) < 0) break;
          lastOfs = offset;
          offset = (offset << 1) + 1;
          if (offset <= 0) offset = maxOfs;
        }
        if (offset > maxOfs) offset = maxOfs;
        lastOfs += hint;
        offset += hint;
      }
      lastOfs++;
      while (lastOfs < offset) {
        const m = lastOfs + ((offset - lastOfs) >> 1);
        if (S.cmp(key, array[base + m]) < 0) offset = m;
        else lastOfs = m + 1;
      }
      return offset;
    };
    const mergeLow = (S, baseA, lengthAArg, baseB, lengthBArg) => {
      let lengthA = lengthAArg;
      let lengthB = lengthBArg;
      const a = S.a;
      const tmp = S.tmp;
      copy(a, baseA, tmp, 0, lengthA);
      let dest = baseA;
      let cursorTemp = 0;
      let cursorB = baseB;
      let copyB = false;
      a[dest++] = a[cursorB++];
      merge: {
        if (--lengthB === 0) break merge;
        if (lengthA === 1) {
          copyB = true;
          break merge;
        }
        let minGallop = S.minGallop;
        for (;;) {
          let winsA = 0;
          let winsB = 0;
          for (;;) {
            if (S.cmp(a[cursorB], tmp[cursorTemp]) < 0) {
              a[dest++] = a[cursorB++];
              ++winsB;
              --lengthB;
              winsA = 0;
              if (lengthB === 0) break merge;
              if (winsB >= minGallop) break;
            } else {
              a[dest++] = tmp[cursorTemp++];
              ++winsA;
              --lengthA;
              winsB = 0;
              if (lengthA === 1) {
                copyB = true;
                break merge;
              }
              if (winsA >= minGallop) break;
            }
          }
          ++minGallop;
          let first = true;
          while (winsA >= MIN_GALLOP_WINS || winsB >= MIN_GALLOP_WINS || first) {
            first = false;
            minGallop = minGallop - 1 > 1 ? minGallop - 1 : 1;
            S.minGallop = minGallop;
            winsA = gallopRight(S, tmp, a[cursorB], cursorTemp, lengthA, 0);
            if (winsA > 0) {
              copy(tmp, cursorTemp, a, dest, winsA);
              dest += winsA;
              cursorTemp += winsA;
              lengthA -= winsA;
              if (lengthA === 1) {
                copyB = true;
                break merge;
              }
              if (lengthA === 0) break merge;
            }
            a[dest++] = a[cursorB++];
            if (--lengthB === 0) break merge;
            winsB = gallopLeft(S, a, tmp[cursorTemp], cursorB, lengthB, 0);
            if (winsB > 0) {
              copy(a, cursorB, a, dest, winsB);
              dest += winsB;
              cursorB += winsB;
              lengthB -= winsB;
              if (lengthB === 0) break merge;
            }
            a[dest++] = tmp[cursorTemp++];
            if (--lengthA === 1) {
              copyB = true;
              break merge;
            }
          }
          ++minGallop;
          S.minGallop = minGallop;
        }
      }
      if (copyB) {
        copy(a, cursorB, a, dest, lengthB);
        a[dest + lengthB] = tmp[cursorTemp];
      } else if (lengthA > 0) copy(tmp, cursorTemp, a, dest, lengthA);
    };
    const mergeHigh = (S, baseA, lengthAArg, baseB, lengthBArg) => {
      let lengthA = lengthAArg;
      let lengthB = lengthBArg;
      const a = S.a;
      const tmp = S.tmp;
      copy(a, baseB, tmp, 0, lengthB);
      let dest = baseB + lengthB - 1;
      let cursorTemp = lengthB - 1;
      let cursorA = baseA + lengthA - 1;
      let copyA = false;
      a[dest--] = a[cursorA--];
      merge: {
        if (--lengthA === 0) break merge;
        if (lengthB === 1) {
          copyA = true;
          break merge;
        }
        let minGallop = S.minGallop;
        for (;;) {
          let winsA = 0;
          let winsB = 0;
          for (;;) {
            if (S.cmp(tmp[cursorTemp], a[cursorA]) < 0) {
              a[dest--] = a[cursorA--];
              ++winsA;
              --lengthA;
              winsB = 0;
              if (lengthA === 0) break merge;
              if (winsA >= minGallop) break;
            } else {
              a[dest--] = tmp[cursorTemp--];
              ++winsB;
              --lengthB;
              winsA = 0;
              if (lengthB === 1) {
                copyA = true;
                break merge;
              }
              if (winsB >= minGallop) break;
            }
          }
          ++minGallop;
          let first = true;
          while (winsA >= MIN_GALLOP_WINS || winsB >= MIN_GALLOP_WINS || first) {
            first = false;
            minGallop = minGallop - 1 > 1 ? minGallop - 1 : 1;
            S.minGallop = minGallop;
            let k = gallopRight(S, a, tmp[cursorTemp], baseA, lengthA, lengthA - 1);
            winsA = lengthA - k;
            if (winsA > 0) {
              dest -= winsA;
              cursorA -= winsA;
              copy(a, cursorA + 1, a, dest + 1, winsA);
              lengthA -= winsA;
              if (lengthA === 0) break merge;
            }
            a[dest--] = tmp[cursorTemp--];
            if (--lengthB === 1) {
              copyA = true;
              break merge;
            }
            k = gallopLeft(S, tmp, a[cursorA], 0, lengthB, lengthB - 1);
            winsB = lengthB - k;
            if (winsB > 0) {
              dest -= winsB;
              cursorTemp -= winsB;
              copy(tmp, cursorTemp + 1, a, dest + 1, winsB);
              lengthB -= winsB;
              if (lengthB === 1) {
                copyA = true;
                break merge;
              }
              if (lengthB === 0) break merge;
            }
            a[dest--] = a[cursorA--];
            if (--lengthA === 0) break merge;
          }
          ++minGallop;
          S.minGallop = minGallop;
        }
      }
      if (copyA) {
        dest -= lengthA;
        cursorA -= lengthA;
        copy(a, cursorA + 1, a, dest + 1, lengthA);
        a[dest] = tmp[cursorTemp];
      } else if (lengthB > 0) copy(tmp, 0, a, dest - (lengthB - 1), lengthB);
    };
    const mergeAt = (S, i) => {
      const a = S.a;
      const size = S.size;
      let baseA = S.runBase[i];
      let lengthA = S.runLength[i];
      const baseB = S.runBase[i + 1];
      let lengthB = S.runLength[i + 1];
      S.runLength[i] = lengthA + lengthB;
      if (i === size - 3) {
        S.runBase[i + 1] = S.runBase[i + 2];
        S.runLength[i + 1] = S.runLength[i + 2];
      }
      S.size = size - 1;
      const k = gallopRight(S, a, a[baseB], baseA, lengthA, 0);
      baseA += k;
      lengthA -= k;
      if (lengthA === 0) return;
      lengthB = gallopLeft(S, a, a[baseA + lengthA - 1], baseB, lengthB, lengthB - 1);
      if (lengthB === 0) return;
      if (lengthA <= lengthB) mergeLow(S, baseA, lengthA, baseB, lengthB);
      else mergeHigh(S, baseA, lengthA, baseB, lengthB);
    };
    const invariant = (S, n) => n < 2 || S.runLength[n - 2] > S.runLength[n - 1] + S.runLength[n];
    const timSort = (S, length) => {
      if (length < 2) return;
      let remaining = length;
      let low = 0;
      let n = remaining;
      let r = 0;
      while (n >= 64) {
        r |= n & 1;
        n >>= 1;
      }
      const minRun = n + r;
      while (remaining !== 0) {
        let current = countAndMakeRun(S, low, low + remaining);
        if (current < minRun) {
          const forced = minRun < remaining ? minRun : remaining;
          binaryInsertionSort(S, low, low + current, low + forced);
          current = forced;
        }
        S.runBase[S.size] = low;
        S.runLength[S.size] = current;
        S.size++;
        while (S.size > 1) {
          let m = S.size - 2;
          if (!invariant(S, m + 1) || !invariant(S, m)) {
            if (S.runLength[m - 1] < S.runLength[m + 1]) --m;
            mergeAt(S, m);
          } else if (S.runLength[m] <= S.runLength[m + 1]) mergeAt(S, m);
          else break;
        }
        low += current;
        remaining -= current;
      }
      while (S.size > 1) {
        let m = S.size - 2;
        if (m > 0 && S.runLength[m - 1] < S.runLength[m + 1]) --m;
        mergeAt(S, m);
      }
    };
    const checkCompare = (fn) => {
      if (fn !== undefined && typeof fn !== 'function') throw new TypeErrorCtor('The comparison function must be either a function or undefined');
    };
    const receiver = (self, name) => {
      if (self === null || self === undefined) throw new TypeErrorCtor(`Array.prototype.${name} called on null or undefined`);
      return ObjectCtor(self);
    };
    define(ArrayPrototype, 'sort', { sort(comparefn) {
      checkCompare(comparefn);
      const obj = receiver(this, 'sort');
      const len = toLength(obj.length);
      if (len < 2) return obj;
      const a = list();
      let undefinedCount = 0;
      for (let i = 0; i < len; i++) {
        if (!(i in obj)) continue;
        const v = obj[i];
        if (v === undefined) undefinedCount++;
        else a[a.length] = v;
      }
      const n = a.length;
      const S = newState(a, comparefn);
      if (n < 8) binaryInsertionSort(S, 0, 0, n);
      else timSort(S, n);
      let i = 0;
      for (; i < n; i++) obj[i] = a[i];
      for (; i < n + undefinedCount; i++) obj[i] = undefined;
      for (; i < len; i++) delete obj[i];
      return obj;
    } }.sort);
    define(ArrayPrototype, 'toSorted', { toSorted(comparefn) {
      checkCompare(comparefn);
      const obj = receiver(this, 'toSorted');
      const len = toLength(obj.length);
      const out = list();
      if (len === 0) return setPrototypeOf(out, ArrayPrototype);
      if (len === 1) {
        out[0] = obj[0];
        return setPrototypeOf(out, ArrayPrototype);
      }
      if (len > 4294967295) throw new RangeErrorCtor('Invalid array length');
      const a = list();
      let undefinedCount = 0;
      for (let i = 0; i < len; i++) {
        const v = obj[i];
        if (v === undefined) undefinedCount++;
        else a[a.length] = v;
      }
      const n = a.length;
      timSort(newState(a, comparefn), n);
      let i = 0;
      for (; i < n; i++) out[i] = a[i];
      for (; i < len; i++) out[i] = undefined;
      return setPrototypeOf(out, ArrayPrototype);
    } }.toSorted);
  }

  // Rule 13.4: the own property names of each built-in are those of node 26 (Profile::BUILTIN_MEMBERS).
  // Every other own name goes; a listed name that QuickJS lacks is an accessor that ends the run.
  // Date.prototype.toTemporalInstant counts as the absent global Temporal. The Intl owners are
  // done when Intl loads (fitMembers). For the other owners, MEMBER_PLAN holds the difference
  // between QuickJS-ng 0.18.0 and the profile, made with fitMembers on an engine that did not fit
  // them: a scan of all 125 owners in each run cost about 0.9 ms of the start. The conformance case
  // builtin-members fails when the plan no longer matches the engine or the profile.
  const MEMBER_PLAN = [
    ['ArrayBuffer.prototype', ['immutable', 'sliceToImmutable', 'transferToImmutable'], []],
    ['Date.prototype', [], ['toTemporalInstant']],
    ['Error', ['prepareStackTrace'], []],
    ['Error.prototype', ['stack'], []],
    ['Function.prototype', ['fileName', 'lineNumber', 'columnNumber'], []],
    ['Iterator', ['zip', 'zipKeyed'], []],
    ['Iterator.prototype', ['chunks', 'windows', 'includes', 'join'], []],
    ['Math', ['sumPrecise'], []],
    ['RegExp', [], ['$&', "$'", '$+', '$1', '$2', '$3', '$4', '$5', '$6', '$7', '$8', '$9', '$_', '$`', 'input', 'lastMatch', 'lastParen', 'leftContext', 'rightContext']],
  ];
  const memberAccessor = (target, name, label) => {
    const access = function () { return absent(label); };
    defineProperty(target, name, { get: access, set: access, enumerable: false, configurable: true });
  };
  const ownValue = (owner, key) => {
    const d = getOwnPropertyDescriptor(owner, key);
    return d !== undefined && hasOwn(d, 'value') && ((typeof d.value === 'object' && d.value !== null) || typeof d.value === 'function') ? d.value : undefined;
  };
  const ownerAt = (path) => {
    let owner = G;
    let start = 0;
    for (let j = 0; j <= path.length && owner !== undefined; j++) {
      if (j === path.length || path[j] === '.') {
        owner = ownValue(owner, slice(path, start, j));
        start = j + 1;
      }
    }
    return owner;
  };
  const fitMembers = (intlOnly) => {
    const paths = keysOf(P.builtinMembers);
    for (let i = 0; i < paths.length; i++) {
      const path = paths[i];
      const isIntl = slice(path, 0, 5) === 'Intl.' || path === 'Intl';
      if (isIntl !== intlOnly) continue;
      const owner = ownerAt(path);
      if (owner === undefined) continue;
      const listed = P.builtinMembers[path];
      const want = create(null);
      for (let k = 0; k < listed.length; k++) want[listed[k]] = true;
      const own = getOwnPropertyNames(owner);
      for (let k = 0; k < own.length; k++) {
        if (want[own[k]] === true) continue;
        try {
          delete owner[own[k]];
        } catch {
          // a property that the engine does not let go
        }
      }
      for (let k = 0; k < listed.length; k++) {
        const name = listed[k];
        if (path === 'Date.prototype' && name === 'toTemporalInstant') memberAccessor(owner, name, 'Temporal');
        else if (!hasOwn(owner, name)) memberAccessor(owner, name, `${path}.${name}`);
      }
    }
  };
  for (let i = 0; i < MEMBER_PLAN.length; i++) {
    const path = MEMBER_PLAN[i][0];
    const drop = MEMBER_PLAN[i][1];
    const add = MEMBER_PLAN[i][2];
    const owner = ownerAt(path);
    if (owner === undefined) continue;
    for (let k = 0; k < drop.length; k++) delete owner[drop[k]];
    for (let k = 0; k < add.length; k++) memberAccessor(owner, add[k], path === 'Date.prototype' && add[k] === 'toTemporalInstant' ? 'Temporal' : `${path}.${add[k]}`);
  }

  // ---- the run (section 6) ----
  let top = { state: 'pending', value: undefined };
  const unhandled = new MapCtor();
  const start = (fn, form) => {
    let p;
    try {
      const program = form === 2 ? fn() : fn;
      p = program();
    } catch (e) {
      top = { state: 'rejected', value: e };
      return;
    }
    // The harness reads the program promise with the intrinsic then(): an own constructor of
    // undefined makes then() use the intrinsic Promise (rule 12.5).
    defineProperty(p, 'constructor', { value: undefined, writable: false, enumerable: false, configurable: false });
    apply(promiseThen, p, [(v) => { top = { state: 'fulfilled', value: v }; }, (e) => { top = { state: 'rejected', value: e }; }]);
  };
  const settle = (id, ok, payload) => {
    const p = mapGet(pending, id);
    mapDelete(pending, id);
    if (ended || p === undefined) return;
    if (ok) p.resolveCall(payload);
    else {
      const e = new ErrorCtor(payload);
      wmSet(toolErrors, e, payload);
      p.rejectCall(e);
    }
  };
  // The host promise rejection tracker of QuickJS (rule 6.5).
  const track = (promise, reason, handled) => {
    if (handled) mapDelete(unhandled, promise);
    else mapSet(unhandled, promise, reason);
  };
  // Rule 6.7: the checks at the end of a run, in this order.
  const finish = () => {
    if (top.state === 'rejected') return programError(top.value, '');
    if (apply(mapSizeGet, unhandled, []) > 0) {
      const first = apply(mapIteratorNext, apply(mapValues, unhandled, []), []).value;
      return programError(first, message('unhandled', { text: '' }));
    }
    if (top.state === 'pending') return { ok: false, type: 'runtime', message: message('neverSettled'), line: null, column: null };
    if (top.value === undefined) return { ok: true, json: 'null', noValue: true };
    let json;
    try {
      json = stringify(top.value);
    } catch (e) {
      // Rule 7.4: a stack overflow is limit, also from a toJSON method; another engine limit too.
      if (isStackOverflow(e)) return { ok: false, type: 'limit', message: message('limitDepth'), line: null, column: null };
      if (engineLimitText(e) !== null) return programError(e, '');
      return { ok: false, type: 'runtime', message: toWellFormed(`${message('notJson')} ${errorText(e)}`), line: null, column: null };
    }
    if (json === undefined) return { ok: false, type: 'runtime', message: message('notJson'), line: null, column: null };
    return { ok: true, json, noValue: false };
  };

  return { prepare, compileError, start, settle, track, finish };
})
