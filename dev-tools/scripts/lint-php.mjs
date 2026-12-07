import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import PhpParser from 'php-parser';

const here = path.dirname(fileURLToPath(import.meta.url));
const pluginDir = path.resolve(here, '../../wp-content/plugins/wp-consent-manager');

if (!fs.existsSync(pluginDir)) {
  console.error(`Не найдена папка плагина: ${pluginDir}`);
  console.error('Проверьте расположение dev-tools и wp-content/plugins/wp-consent-manager.');
  process.exit(2);
}

const engine = new PhpParser({
  parser: { extractDoc: false, suppressErrors: false, version: '8.1' },
  ast: { withPositions: true }
});

function walk(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const fullPath = path.join(dir, entry.name);
    if (entry.isDirectory()) return walk(fullPath);
    return entry.isFile() && entry.name.endsWith('.php') ? [fullPath] : [];
  });
}

const files = walk(pluginDir);
let failures = 0;
console.log(`PHP parser: проверка ${files.length} файлов в ${pluginDir}\n`);

for (const file of files) {
  const source = fs.readFileSync(file, 'utf8').replace(/^\uFEFF?\s*<\?php\s*/, '');
  try {
    engine.parseCode(source, file);
    console.log(`OK   ${path.relative(pluginDir, file)}`);
  } catch (error) {
    failures += 1;
    const line = error.lineNumber ?? error.line ?? '?';
    console.error(`FAIL ${path.relative(pluginDir, file)}: ${error.message} (строка ${line})`);
  }
}

console.log(failures ? `\nОшибок разбора: ${failures}` : '\nВсе PHP-файлы прошли проверку парсером.');
process.exitCode = failures ? 1 : 0;
