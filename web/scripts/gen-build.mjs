// Gera o que depende do build: index.html com bootstrap.js inline, configuração do adaptador e nomes de paleta.
// Uso: node scripts/gen-build.mjs <mock|http> <url-base-da-api>
import { readFileSync, writeFileSync } from 'node:fs';

const [mode = 'mock', apiBase = 'http://localhost:4720/api'] = process.argv.slice(2);
if (!['mock', 'http'].includes(mode)) throw new Error(`modo inválido: ${mode}`);
const root = new URL('../../', import.meta.url); // raiz do repositório
const tokens = JSON.parse(readFileSync(new URL('packages/tokens/palettes.json', root), 'utf8'));
const bootstrap = readFileSync(new URL('packages/tokens/bootstrap.js', root), 'utf8');
const template = readFileSync(new URL('./index.template.html', import.meta.url), 'utf8');

writeFileSync(new URL('../src/index.html', import.meta.url), template.replace('<!--BOOTSTRAP-->', `<script>\n${bootstrap}</script>`));
writeFileSync(
  new URL('../src/app/core/build-config.ts', import.meta.url),
  `// Gerado por scripts/gen-build.mjs. Não editar.\nexport const API_MODE: 'mock' | 'http' = '${mode}';\nexport const API_BASE = ${JSON.stringify(apiBase)};\n`,
);
writeFileSync(
  new URL('../src/app/core/palettes.ts', import.meta.url),
  `// Gerado por scripts/gen-build.mjs a partir de packages/tokens/palettes.json. Não editar.\nexport interface PaletteInfo { id: string; mode: 'light' | 'dark'; name: { pt: string; en: string; es: string } }\nexport const DEFAULT_PALETTE = ${JSON.stringify(tokens.default)};\nexport const PALETTES: readonly PaletteInfo[] = ${JSON.stringify(tokens.palettes.map((p) => ({ id: p.id, mode: p.mode, name: p.name })), null, 2)};\n`,
);
console.log(`build: modo=${mode}, palettes=${tokens.palettes.length}`);
