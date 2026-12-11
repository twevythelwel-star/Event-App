// Minifies every public/css/*.css into a sibling *.min.css with lightningcss (already a dev dependency via
// Tailwind CSS v4), then concatenates the modules each layout needs into one bundle so a page makes a single
// stylesheet request. Run with `npm run minify:css` after editing any public/css/*.css; layouts load the bundles,
// the per-module .min.css files stay available for pages that need them individually.
import { transform } from 'lightningcss';
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = fileURLToPath(new URL('../public/css/', import.meta.url));

const minified = new Map();
for (const file of readdirSync(dir).filter((f) => f.endsWith('.css') && !f.endsWith('.min.css'))) {
    const source = readFileSync(join(dir, file), 'utf8');
    const { code } = transform({ filename: file, code: Buffer.from(source), minify: true });
    writeFileSync(join(dir, file.replace(/\.css$/, '.min.css')), code);
    minified.set(file, Buffer.from(code).toString('utf8'));
    console.log(`${file}: ${source.length} -> ${code.length} bytes`);
}

// One bundle per layout, in cascade order (tokens must come first).
const bundles = {
    'bundle-app.min.css': [
        '01-tokens.css', '01-tokens-light.css', '02-typography-layout.css', '03-buttons-forms.css', '04-surfaces-cards.css',
        '05-navigation-motion.css', '06-components.css', '06-progressive-disclosure.css',
        '07-page-specific.css', '08-button-variants.css', '09-icon-system.css',
        '10-responsive.css', '11-mobile-enhancements.css', '13-public-discovery.css', 'theme-toggle.css',
        'brand.css', 'animations.css', '14-inline-utilities.css',
    ],
    'bundle-admin.min.css': [
        '01-tokens.css', '01-tokens-light.css', '02-typography-layout.css', '03-buttons-forms.css', '04-surfaces-cards.css',
        '05-navigation-motion.css', '06-components.css', '07-page-specific.css', '08-button-variants.css', '09-icon-system.css', '10-responsive.css', '11-mobile-enhancements.css', 'admin-console.css', 'theme-toggle.css', 'brand.css', 'animations.css', '14-inline-utilities.css',
    ],
};

for (const [bundle, modules] of Object.entries(bundles)) {
    const css = modules.map((m) => minified.get(m) ?? '').join('\n');
    writeFileSync(join(dir, bundle), css);
    console.log(`${bundle}: ${modules.length} modules, ${css.length} bytes`);
}
