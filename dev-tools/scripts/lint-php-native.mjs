import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const pluginDir = path.resolve(here, '../../wp-content/plugins/wp-consent-manager');
const phpBin = process.env.PHP_BIN || 'php';

function walk(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const fullPath = path.join(dir, entry.name);
    if (entry.isDirectory()) return walk(fullPath);
    return entry.isFile() && entry.name.endsWith('.php') ? [fullPath] : [];
  });
}

if (!fs.existsSync(pluginDir)) {
  console.error(`Не найдена папка плагина: ${pluginDir}`);
  process.exit(2);
}

const files = walk(pluginDir);
let failures = 0;
for (const file of files) {
  const result = spawnSync(phpBin, ['-l', file], { encoding: 'utf8', windowsHide: true });
  if (result.error) {
    console.error(`Не удалось запустить PHP (${phpBin}): ${result.error.message}`);
    console.error('Укажите PHP_BIN с путём к php.exe или добавьте PHP в PATH.');
    process.exit(2);
  }
  if (result.status !== 0) {
    failures += 1;
    console.error(`FAIL ${path.relative(pluginDir, file)}\n${result.stdout}${result.stderr}`);
  } else {
    console.log(`OK   ${path.relative(pluginDir, file)}`);
  }
}
console.log(failures ? `\nОшибок PHP: ${failures}` : '\nPHP -l: все файлы прошли проверку синтаксиса.');
process.exitCode = failures ? 1 : 0;
