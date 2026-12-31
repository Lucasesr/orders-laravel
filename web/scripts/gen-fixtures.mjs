// Gera src/app/core/api/fixture-data.ts a partir de contracts/fixtures/orders.json (fonte única dos dados fictícios).
import { readFileSync, writeFileSync } from 'node:fs';

const source = readFileSync(new URL('../../contracts/fixtures/orders.json', import.meta.url), 'utf8');
JSON.parse(source); // falha cedo se a fixture estiver inválida
writeFileSync(
  new URL('../src/app/core/api/fixture-data.ts', import.meta.url),
  `// Gerado por scripts/gen-fixtures.mjs. Não editar: a fonte é contracts/fixtures/orders.json.\nexport const FIXTURE: unknown = ${source.trim()};\n`,
);
console.log('fixture-data.ts gerado');
