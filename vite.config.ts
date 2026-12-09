import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig(({ command }) => ({
    resolve: {
        dedupe: ['react', 'react-dom'],
    },
    server: {
        watch: {
            // Vite watches the whole project except node_modules and .git.
            // vendor and storage hold nothing it serves, but on Windows they
            // add ~16,000 entries for chokidar to walk, costing about 5 seconds
            // of CPU and 180 MB on every start and every restart (a .env edit
            // restarts the server). macOS's native watcher hides that cost.
            ignored: ['**/vendor/**', '**/storage/**'],
        },
    },
    ssr: {
        // Bundle every dependency into `bootstrap/ssr/ssr.js`. Nothing is ever
        // built or installed on the shared host and the deploy does not ship
        // `node_modules`, so an externalised import is a package Node cannot
        // resolve at runtime: the process exits with ERR_MODULE_NOT_FOUND,
        // Inertia catches the connection failure and every page silently falls
        // back to client-side rendering. Vite externalises anything listed in
        // `dependencies` by default, so leaving this off means each new frontend
        // package is one more chance to break SSR without a failing build.
        //
        // It also settles the `novel` -> `react-tweet` case: that package
        // imports a CSS module, which Node would refuse to `import` with
        // ERR_UNKNOWN_FILE_EXTENSION. Bundled, Vite handles the stylesheet.
        //
        // Build only: the dev server's SSR module runner evaluates inlined
        // dependencies as ES modules without CommonJS interop, so inlining
        // `react` there throws "module is not defined". In dev, `node_modules`
        // is present, so everything else resolves normally; only `react-tweet`
        // still has to be inlined for its CSS module import, along with
        // `novel`, which imports it (an externalised `novel` would load
        // `react-tweet` through Node and bypass Vite).
        noExternal: command === 'build' ? true : ['novel', 'react-tweet'],
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],

            refresh: true,
            detectTls: false,
        }),
        // `app.tsx` supplies a manual `setup` callback, which opts out of the
        // plugin's automatic SSR handling, so the SSR entry is named explicitly.
        inertia({
            ssr: {
                entry: 'resources/js/ssr.tsx',
            },
        }),
        react(),
        // plugin-react 6 dropped its `babel` option. React Compiler runs through
        // the separate Babel plugin instead of the experimental Rust compiler.
        babel({ presets: [reactCompilerPreset()] }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ],
}));
