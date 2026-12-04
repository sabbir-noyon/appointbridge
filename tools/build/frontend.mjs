import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
await build({
  absWorkingDir: root,
  entryPoints: [
    { in: 'frontend/admin/index.tsx', out: 'admin' },
    { in: 'frontend/block/index.ts', out: 'block' },
    { in: 'frontend/public/index.ts', out: 'public' },
    { in: 'frontend/public/style.css', out: 'public' },
  ],
  outdir: 'build',
  bundle: true,
  format: 'iife',
  target: ['es2022'],
  jsx: 'automatic',
  alias: {
    '@wordpress/element': './frontend/wp/element.ts',
    'react/jsx-runtime': './frontend/wp/jsx-runtime.ts',
  },
  minify: true,
  sourcemap: false,
  legalComments: 'eof',
  logLevel: 'info',
});
