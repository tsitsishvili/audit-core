import { defineConfig } from 'vite';
import { resolve } from 'node:path';

export default defineConfig({
  // The manifest keys entries relative to the root, so the views keep looking up `resources/...`.
  root: resolve(import.meta.dirname),
  publicDir: false,
  build: {
    emptyOutDir: true,
    manifest: 'manifest.json',
    outDir: resolve(import.meta.dirname, 'public/vendor/elastic-audit'),
    rollupOptions: {
      input: {
        styles: resolve(import.meta.dirname, 'resources/css/elastic-audit.css'),
        alpine: resolve(import.meta.dirname, 'resources/js/alpine.js'),
        chart: resolve(import.meta.dirname, 'resources/js/chart.js'),
      },
      output: {
        assetFileNames: '[name]-[hash][extname]',
        entryFileNames: '[name]-[hash].js',
      },
    },
  },
});
