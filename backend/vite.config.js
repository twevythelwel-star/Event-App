import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        tailwindcss(),
    ],
    build: {
        // Keep individual chunks under the performance budget (docs/performance.md):
        // warn early when a bundle grows past ~150KB minified so code splitting
        // (manualChunks below, or dynamic import()) gets added before it ships.
        chunkSizeWarningLimit: 150,
        rollupOptions: {
            output: {
                // Split vendor code from first-party code so framework upgrades
                // do not invalidate the app chunk's long-lived cache entry, and
                // so unused vendor weight can be tree-shaken per entry point.
                manualChunks(id) {
                    if (!id.includes('node_modules')) {
                        return undefined;
                    }
                    if (id.includes('laravel') || id.includes('@inertiajs') || id.includes('alpinejs')) {
                        return 'vendor-framework';
                    }
                    return 'vendor';
                },
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
