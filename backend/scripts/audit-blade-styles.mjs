// Audits Blade views after inline-style conversion. Reports:
//   1. style="..." attributes containing unbalanced Blade output (syntax risk)
//   2. tags with more than one real class="..." attribute
//   3. elements carrying iu-* classes that still have a fully static style attr
//   4. tags containing Blade block directives (@if etc.) together with iu-* classes
//      (possible unconditional conversion of a conditional style)
//
//   node scripts/audit-blade-styles.mjs

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const viewsDir = join(root, 'resources/views');
const OUTPUT_RE = /({{[\s\S]*?}}|{!![\s\S]*?!!}|<\?[\s\S]*?\?>)/g;
const MASK = '\uE000';
const BLOCK = /@(if|unless|foreach|for|while|auth|guest|production|env|isset|empty|can|cannot|role|hasSection|section|push|once|verbatim|media|switch|show|php|endphp|endforeach|endfor|endwhile|endauth|endguest|endisset|endempty|endcan|endcannot|endcanany|endcannotany|endsection|endpush|endonce|endverbatim|endmedia|endswitch|endshow|enderror|case|break|default|continue)\b/;

function* walk(dir) {
    for (const entry of readdirSync(dir)) {
        const path = join(dir, entry);
        if (statSync(path).isDirectory()) yield* walk(path);
        else if (entry.endsWith('.blade.php')) yield path;
    }
}

function maskOutputs(text) {
    const originals = [];
    const masked = text.replace(OUTPUT_RE, (m) => {
        originals.push(m);
        return `${MASK}${originals.length - 1}${MASK}`;
    });
    return { masked, originals };
}

function skipRanges(src) {
    const ranges = [];
    for (const tag of ['script', 'style']) {
        const re = new RegExp(`<${tag}\\b[^>]*>[\\s\\S]*?<\\/${tag}>`, 'gi');
        let m;
        while ((m = re.exec(src))) ranges.push([m.index, m.index + m[0].length]);
    }
    return ranges;
}
const inRanges = (i, r) => r.some(([s, e]) => i >= s && i < e);

// Naive tag scanner: finds <tag ...> regions, skipping blade outputs.
function* tags(src) {
    const re = /<\/?[a-zA-Z][\w:.-]*/g;
    let m;
    while ((m = re.exec(src))) {
        const start = m.index;
        // find matching '>' skipping outputs and quotes
        let quote = null, i = re.lastIndex;
        for (; i < src.length; i++) {
            if (src.startsWith('{{', i) || src.startsWith('{!!', i) || src.startsWith('<?', i)) {
                const close = src.startsWith('{!!', i) ? '!!}' : src.startsWith('<?', i) ? '?>' : '}}';
                const end = src.indexOf(close, i + 2);
                if (end === -1) break;
                i = end + close.length - 1;
                continue;
            }
            const c = src[i];
            if (quote) { if (c === quote) quote = null; }
            else if (c === '"' || c === "'") quote = c;
            else if (c === '>') break;
        }
        if (i < src.length) yield { start, end: i + 1, text: src.slice(start, i + 1) };
        re.lastIndex = Math.max(re.lastIndex, i);
    }
}

const issues = { unbalanced: [], dupClass: [], leftoverStatic: [], conditional: [] };

for (const file of walk(viewsDir)) {
    const src = readFileSync(file, 'utf8');
    const ranges = skipRanges(src);
    const rel = relative(root, file);

    // 1. unbalanced blade inside style attrs
    const sre = /(\s)style="([^"]*)"/g;
    let sm;
    while ((sm = sre.exec(src))) {
        if (inRanges(sm.index, ranges)) continue;
        const body = sm[2];
        const opens = (body.match(/{{/g) || []).length + (body.match(/{!!/g) || []).length;
        const closes = (body.match(/}}/g) || []).length + (body.match(/!!}/g) || []).length;
        if (opens !== closes) issues.unbalanced.push(`${rel}:${src.slice(0, sm.index).split('\n').length} :: ${body.slice(0, 100)}`);
    }

    for (const tag of tags(src)) {
        if (inRanges(tag.start, ranges)) continue;
        const { masked } = maskOutputs(tag.text);
        const hasIU = /(^|\s)iu-[a-z0-9-]+/.test(masked);

        // 2. duplicate real class attributes
        const classRe = /(?<![:@\w.-])class\s*=/g;
        const onMasked = masked; // positions same length? no — masked shorter. count only.
        const count = (onMasked.match(classRe) || []).length;
        if (count > 1) issues.dupClass.push(`${rel} :: ${tag.text.slice(0, 140).replace(/\s+/g, ' ')}`);

        // 3. iu classes + fully static style attr remaining
        const styleM = /(\s)style="([^"]*)"/.exec(masked);
        if (hasIU && styleM) {
            const bodyMasked = styleM[2];
            if (!bodyMasked.includes(MASK)) {
                issues.leftoverStatic.push(`${rel} :: ${styleM[2].slice(0, 100)}`);
            }
        }

        // 4. block directive inside tag + iu classes
        if (hasIU && BLOCK.test(masked)) {
            issues.conditional.push(`${rel} :: ${tag.text.slice(0, 160).replace(/\s+/g, ' ')}`);
        }
    }
}

for (const [k, v] of Object.entries(issues)) {
    console.log(`\n=== ${k}: ${v.length} ===`);
    for (const line of v.slice(0, 60)) console.log('  ' + line);
    if (v.length > 60) console.log(`  … and ${v.length - 60} more`);
}
