// Converts inline `style="..."` attributes in Blade views into generated utility
// classes, so presentation rules live in the stylesheet cascade instead of markup.
//
//   node scripts/inline-styles-to-classes.mjs          # rewrite views + emit CSS
//   node scripts/inline-styles-to-classes.mjs --dry    # report only, no writes
//
// Static declarations become `.iu-<prop>-<value>` classes in
// public/css/14-inline-utilities.css (appended last in both CSS bundles).
// Declarations containing Blade/PHP output stay in a residual style attribute.
// Blade output is masked before declarations are split on ';' so PHP string
// literals containing ';' or ':' cannot corrupt the parse. Attributes wrapped
// in Blade control directives (@if … @endif inside the tag) are left alone.
// Classes carry !important for normal properties; properties mutated by page
// JavaScript are emitted without it (with a [class] specificity boost) so
// runtime el.style.* assignments keep working.

import { readdirSync, readFileSync, writeFileSync, statSync, existsSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const viewsDir = join(root, 'resources/views');
const cssOut = join(root, 'public/css/14-inline-utilities.css');
const manifestPath = join(root, 'scripts/.inline-utilities.json');
const dryRun = process.argv.includes('--dry');
// --include-scripts also converts style="…" inside <script> blocks (JS-built
// markup); --files limits the run to the given paths. Both are for the
// one-off pass over JS template literals.
const includeScripts = process.argv.includes('--include-scripts');
const fileArgs = process.argv.slice(2).filter((a) => !a.startsWith('--'));

// Blade/PHP output regions: {{ ... }}, {!! ... !!}, <? ... ?>.
const OUTPUT_RE = /({{[\s\S]*?}}|{!![\s\S]*?!!}|<\?[\s\S]*?\?>|\$\{[\s\S]*?\})/g;
const MASK = '\uE000';

// Blade block directives that can wrap attributes inside a tag. A style
// attribute appearing after one of these (before its @endif) is conditional
// and must not become an unconditional class.
const BLOCK_DIRECTIVE = /@(if|unless|foreach|for|while|auth|guest|production|env|isset|empty|can|cannot|elsecan|canany|cannotany|role|hasSection|section|push|once|verbatim|media|switch|show|error|php|endphp|endforeach|endfor|endwhile|endauth|endguest|endisset|endempty|endcan|endcannot|endcanany|endcannotany|endsection|endpush|endonce|endverbatim|endmedia|endswitch|endshow|enderror|case|break|default|continue)\b/;

function maskOutputs(text) {
    const originals = [];
    const masked = text.replace(OUTPUT_RE, (m) => {
        originals.push(m);
        return `${MASK}${originals.length - 1}${MASK}`;
    });
    return { masked, originals };
}

function unmask(text, originals) {
    return text.replace(new RegExp(`${MASK}(\\d+)${MASK}`, 'g'), (_, i) => originals[Number(i)]);
}

function* walk(dir) {
    for (const entry of readdirSync(dir)) {
        const path = join(dir, entry);
        if (statSync(path).isDirectory()) yield* walk(path);
        else if (entry.endsWith('.blade.php')) yield path;
    }
}

// Ranges of <script>/<style> blocks whose contents must not be touched.
function skipRanges(src) {
    const ranges = [];
    for (const tag of includeScripts ? ['style'] : ['script', 'style']) {
        const re = new RegExp(`<${tag}\\b[^>]*>[\\s\\S]*?<\\/${tag}>`, 'gi');
        let m;
        while ((m = re.exec(src))) ranges.push([m.index, m.index + m[0].length]);
    }
    return ranges;
}

function inRanges(index, ranges) {
    return ranges.some(([s, e]) => index >= s && index < e);
}

function slug(value) {
    return value
        .toLowerCase()
        .replace(/var\((--[\w-]+)\)/g, 'var-$1')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

// Locate the enclosing tag bounds. Blade output regions are skipped so a '>'
// inside {{ ... }} (e.g. `=>` in a merge array or a comparison) cannot end the
// tag early; quotes are tracked so '>' inside attribute values is ignored.
function tagBounds(src, index) {
    let start = -1;
    for (let i = index - 1; i >= 0; i--) {
        if (src[i] === '<' && /[a-zA-Z/]/.test(src[i + 1] ?? '')) { start = i; break; }
        if (src[i] === '<' && src[i + 1] === '<') break;
    }
    if (start === -1) return null;
    let quote = null;
    for (let i = start + 1; i < src.length; i++) {
        if (src.startsWith('{{', i) || src.startsWith('{!!', i) || src.startsWith('<?', i)) {
            const close = src.startsWith('{!!', i) ? '!!}' : src.startsWith('<?', i) ? '?>' : '}}';
            const end = src.indexOf(close, i + 2);
            if (end === -1) return null;
            i = end + close.length - 1;
            continue;
        }
        const c = src[i];
        if (quote) {
            if (c === quote) quote = null;
        } else if (c === '"' || c === "'") {
            quote = c;
        } else if (c === '>') {
            return [start, i + 1];
        }
    }
    return null;
}

const classFor = new Map(); // normalized "prop:value" -> class name
const utilities = new Map(); // class name -> "prop: value"

// Properties that page JavaScript mutates through el.style.*. Their utilities
// must NOT use !important, or a stylesheet rule would beat the inline style
// the script assigns at runtime. These classes also get a [class] specificity
// boost so they still outrank ordinary single-class rules.
const JS_MUTABLE_PROPS = new Set([
    'display', 'visibility', 'opacity', 'color', 'background-color',
    'background-image', 'border-color', 'border-left', 'width', 'height',
    'min-height', 'max-height', 'min-width', 'max-width', 'top', 'left',
    'right', 'bottom', 'padding', 'margin', 'font-weight', 'font-size',
    'white-space', 'overflow', 'overflow-x', 'overflow-y', 'grid-template-columns',
    'grid-template-rows', 'transition', 'transform', 'object-position',
    'object-fit', 'z-index', 'position', 'border-radius', 'box-shadow',
    'color-scheme', 'text-decoration', 'outline', 'cursor', 'pointer-events',
]);

// Persist the generated map so re-runs keep utilities whose source style
// attributes were already converted in a previous pass.
if (existsSync(manifestPath)) {
    try {
        const saved = JSON.parse(readFileSync(manifestPath, 'utf8'));
        for (const [name, decl] of Object.entries(saved.utilities ?? {})) {
            utilities.set(name, decl);
            const i = decl.indexOf(':');
            if (i > 0) {
                classFor.set(`${decl.slice(0, i).trim()}:${decl.slice(i + 1).trim()}`, name);
            }
        }
    } catch { /* corrupt manifest: rebuilt below */ }
}

function utilityClass(prop, value) {
    const key = `${prop}:${value}`;
    if (!classFor.has(key)) {
        let name = `iu-${slug(prop)}-${slug(value)}`;
        let n = 2;
        while (utilities.has(name) && utilities.get(name) !== `${prop}: ${value}`) {
            name = `iu-${slug(prop)}-${slug(value)}-${n++}`;
        }
        classFor.set(key, name);
        utilities.set(name, `${prop}: ${value}`);
    }
    return classFor.get(key);
}

let filesChanged = 0;
let attrsConverted = 0;
let attrsPartial = 0;
let attrsSkipped = 0;
const leftovers = [];
const skippedConditional = [];

const targets = fileArgs.length
    ? fileArgs.map((a) => (a.startsWith(root) ? a : join(root, a)))
    : [...walk(viewsDir)];

for (const file of targets) {
    if (!existsSync(file)) continue;
    const src = readFileSync(file, 'utf8');
    const ranges = skipRanges(src);
    const re = /(\s)style="([^"]*)"/g;
    const edits = []; // {start, end, text}
    const editedTags = []; // tag bounds already rewritten (multiple style attrs per tag)
    let m;

    while ((m = re.exec(src))) {
        const attrStart = m.index + m[1].length;
        const body = m[2];
        if (inRanges(attrStart, ranges)) continue;
        if (editedTags.some(([s, e]) => attrStart >= s && attrStart <= e)) continue;
        if (body.trim() === '') { attrsSkipped++; continue; }
        // Inside <script> blocks a style value may be JS string concatenation
        // ('…' + var + '…'); only purely static CSS is safe to convert there.
        if (includeScripts && /['"`+]/.test(body)) { attrsSkipped++; continue; }

        // Mask Blade/PHP output before splitting declarations on ';'.
        const { masked, originals } = maskOutputs(body);
        if (/@[a-zA-Z]+\s*\(/.test(masked.replace(new RegExp(`${MASK}\\d+${MASK}`, 'g'), ''))) {
            attrsSkipped++; // Blade directive inside the attribute body
            continue;
        }

        const pieces = masked.split(';').map((p) => p.trim()).filter(Boolean);
        const byProp = new Map();
        const residual = [];
        let sawMasked = false;
        for (const piece of pieces) {
            if (piece.includes(MASK)) {
                sawMasked = true;
                residual.push(unmask(piece, originals));
                continue;
            }
            const i = piece.indexOf(':');
            if (i <= 0) continue;
            const prop = piece.slice(0, i).trim().toLowerCase();
            const value = piece.slice(i + 1).trim().replace(/\s+/g, ' ');
            if (!prop || !value) continue;
            if (slug(prop) === '' || slug(value) === '') { residual.push(piece); continue; }
            byProp.set(prop, { prop, value });
        }
        void sawMasked;

        const classes = [...byProp.values()].map((d) => utilityClass(d.prop, d.value));
        if (classes.length === 0) { attrsSkipped++; continue; }

        const bounds = tagBounds(src, attrStart);
        if (!bounds) { attrsSkipped++; continue; }
        const [ts, te] = bounds;
        const tag = src.slice(ts, te);
        const attrOffsetInTag = attrStart - ts;

        // A Blade block directive earlier in this tag may wrap the style
        // attribute (@if … style="…" … @endif); converting would make it
        // unconditional, so leave it inline. Outputs are masked first so a
        // literal '@if' inside {{ }} cannot trigger a false positive.
        const prefix = tag.slice(0, attrOffsetInTag);
        const { masked: maskedPrefix } = maskOutputs(prefix);
        if (BLOCK_DIRECTIVE.test(maskedPrefix)) {
            skippedConditional.push(`${relative(root, file)} :: ${body.slice(0, 80)}`);
            attrsSkipped++;
            continue;
        }

        // class="…" must be a real attribute, not text inside {{ }} outputs.
        const outputRangesInTag = [];
        {
            const r = new RegExp(OUTPUT_RE.source, 'g');
            let om;
            while ((om = r.exec(tag))) outputRangesInTag.push([om.index, om.index + om[0].length]);
        }
        let classMatch = null;
        const classRe = /(?<![:@\w.-])class\s*=\s*("([^"]*)"|'([^']*)')/g;
        let cm;
        while ((cm = classRe.exec(tag))) {
            if (!outputRangesInTag.some(([s, e]) => cm.index >= s && cm.index < e)) {
                classMatch = cm;
                break;
            }
        }

        const residualStyle = residual.map((r) => unmask(r, originals)).join('; ');
        const newClasses = classes.join(' ');

        let newTag;
        if (classMatch) {
            const quote = classMatch[1][0];
            const existing = classMatch[2] ?? classMatch[3] ?? '';
            const merged = `${existing} ${newClasses}`.trim();
            newTag = tag.slice(0, classMatch.index) + `class=${quote}${merged}${quote}` + tag.slice(classMatch.index + classMatch[0].length);
        } else {
            const nameMatch = /^<\s*[a-zA-Z][\w:.-]*/.exec(tag);
            const insertAt = nameMatch ? nameMatch[0].length : 1;
            newTag = `${tag.slice(0, insertAt)} class="${newClasses}"${tag.slice(insertAt)}`;
        }

        // Re-apply the reduced style attribute (or drop it when fully static).
        const styleRe = /(\s)style="[^"]*"/;
        const styleMatch = styleRe.exec(newTag);
        if (styleMatch) {
            newTag = residualStyle
                ? newTag.slice(0, styleMatch.index) + ` style="${residualStyle}"` + newTag.slice(styleMatch.index + styleMatch[0].length)
                : newTag.slice(0, styleMatch.index) + newTag.slice(styleMatch.index + styleMatch[0].length);
        }

        edits.push({ start: ts, end: te, text: newTag });
        editedTags.push([ts, te]);
        if (residualStyle) {
            attrsPartial++;
            leftovers.push(`${relative(root, file)} :: ${body.slice(0, 120)}  =>  ${residualStyle.slice(0, 120)}`);
        } else {
            attrsConverted++;
        }
    }

    if (edits.length === 0) continue;
    edits.sort((a, b) => b.start - a.start);
    let out = src;
    for (const e of edits) out = out.slice(0, e.start) + e.text + out.slice(e.end);
    filesChanged++;
    if (!dryRun) writeFileSync(file, out);
}

// Emit the utilities stylesheet in two tiers (see header comment).
const cssLines = [
    '/* ==========================================================================',
    '   GENERATED INLINE-STYLE UTILITIES — DO NOT EDIT BY HAND',
    '   Produced by scripts/inline-styles-to-classes.mjs from Blade style attributes.',
    '   Loaded last in both bundles. Properties mutated by page JavaScript are',
    '   emitted without !important (with a [class] specificity boost) so runtime',
    '   el.style assignments still win; everything else keeps !important to',
    '   preserve the precedence inline styles had over the normal cascade.',
    '   ==========================================================================',
    '   */',
    '',
];
for (const [name, decl] of [...utilities.entries()].sort()) {
    const prop = decl.slice(0, decl.indexOf(':')).trim().toLowerCase();
    if (JS_MUTABLE_PROPS.has(prop)) {
        cssLines.push(`.${name}[class] { ${decl}; }`);
    } else {
        cssLines.push(`.${name} { ${decl} !important; }`);
    }
}
cssLines.push('');
const css = cssLines.join('\n');

if (!dryRun) {
    writeFileSync(cssOut, css);
    writeFileSync(manifestPath, JSON.stringify({ utilities: Object.fromEntries(utilities) }, null, 2));
}

console.log(JSON.stringify({
    dryRun,
    filesChanged,
    attrsConverted,
    attrsPartial,
    attrsSkipped,
    skippedConditional: skippedConditional.length,
    uniqueUtilities: utilities.size,
    residualStyles: leftovers.length,
}, null, 2));

if (skippedConditional.length) {
    console.log('\nSkipped (conditional attributes):');
    for (const l of skippedConditional.slice(0, 40)) console.log('  ' + l);
}
if (leftovers.length) {
    console.log('\nResidual dynamic styles (first 40):');
    for (const l of leftovers.slice(0, 40)) console.log('  ' + l);
}
