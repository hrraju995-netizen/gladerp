import { fileURLToPath } from 'node:url';
import { defineConfig, normalizePath } from 'vite';
import tailwindcss from '@tailwindcss/vite';

const projectRoot = fileURLToPath(new URL('.', import.meta.url));
const stylesheet = normalizePath(fileURLToPath(new URL('./resources/css/app.css', import.meta.url)));
const expectedSources = [
    "@import 'tailwindcss';",
    '',
    "@source '../../vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php';",
    "@source '../../storage/framework/views/*.php';",
].join('\n');

// Preview-only transformation: leave the application's stylesheet unchanged on disk.
const previewSources = {
    name: 'shade-preview-explicit-sources',
    enforce: 'pre',
    transform(code, id) {
        if (normalizePath(id.split('?')[0]) !== stylesheet) return;
        const normalized = code.replace(/\r\n/g, '\n');
        if (!normalized.startsWith(expectedSources)) {
            throw new Error('Preview CSS source header changed; review the source boundary before building.');
        }
        const remaining = normalized.slice(expectedSources.length);
        if (/@(?:import|source|config|plugin)\b|url\s*\(/i.test(remaining)) {
            throw new Error('Preview CSS contains additional imports or sources requiring review.');
        }
        return {
            code: [
                "@import 'tailwindcss' source(none);",
                "@source '../views/**/*.blade.php';",
                "@source '../js/**/*.js';",
                "@source '../../vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php';",
                remaining,
            ].join('\n'),
            map: null,
        };
    },
};

export default defineConfig(({ command }) => {
    if (command !== 'build') throw new Error('This configuration is for asset builds only, not a server.');

    return {
        root: projectRoot,
        envDir: false,
        envPrefix: [],
        publicDir: false,
        base: '/preview-build/',
        cacheDir: 'node_modules/.cache/shade-preview-vite',
        plugins: [previewSources, tailwindcss()],
        css: { postcss: { plugins: [] } },
        build: {
            outDir: 'public/preview-build',
            emptyOutDir: false,
            manifest: 'manifest.json',
            sourcemap: false,
            rolldownOptions: {
                input: ['resources/css/app.css', 'resources/js/app.js'],
            },
        },
    };
});
