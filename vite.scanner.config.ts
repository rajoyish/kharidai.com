import { defineConfig } from 'vite';

/**
 * Builds the supplier scanner (resources/telegram-scanner) into one
 * self-contained CommonJS file. The shared host has Node but no node_modules,
 * so every dependency is inlined; `.cjs` because package.json says "module".
 */
export default defineConfig({
    publicDir: false,
    ssr: {
        noExternal: true,
        target: 'node',
    },
    build: {
        ssr: 'resources/telegram-scanner/scanner.ts',
        outDir: 'bootstrap/telegram-scanner',
        emptyOutDir: true,
        target: 'node22',
        minify: false,
        rollupOptions: {
            output: {
                format: 'cjs',
                entryFileNames: 'scanner.cjs',
                codeSplitting: false,
            },
        },
    },
});
