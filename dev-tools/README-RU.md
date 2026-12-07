# Инструменты проверки WP Consent Manager (Windows + MAMP + VSCodium)

Эта папка предназначена для локальной разработки. Она **не устанавливается в WordPress** и не загружается на рабочий сайт.

## 1. Куда положить

Распакуйте папку `dev-tools` в корень WordPress-проекта рядом с `wp-content`:

```
test0011/
├─ wp-admin/
├─ wp-content/
│  └─ plugins/
│     └─ wp-consent-manager/
└─ dev-tools/
```

Папка плагина должна называться именно `wp-consent-manager`. Если у вас другое имя/расположение, поправьте `pluginDir` в двух файлах `scripts/lint-php*.mjs` и пути в `package.json` / `phpcs.xml.dist`.

## 2. Установка Node.js-инструментов

Откройте терминал VSCodium в папке `dev-tools` и выполните:

```bash
npm install
```

## 3. Проверки

```bash
npm run lint:php       # разбор PHP 8.1 через php-parser
npm run lint:php:native # настоящий php -l из PHP CLI
npm run lint:js        # ESLint для JS плагина
npm run lint:css       # Stylelint для CSS плагина
npm run lint           # PHP parser + ESLint + Stylelint
npm run probe          # тесты возможностей PHP-парсера
```

### Настройка PHP CLI из MAMP

`lint:php:native` требует `php.exe`. Если команда `php` не находится, укажите полный путь к PHP из вашей установки MAMP.

PowerShell:

```powershell
$env:PHP_BIN = 'C:\MAMP\bin\php\php8.3.1\php.exe'
npm run lint:php:native
```

Git Bash:

```bash
PHP_BIN='/c/MAMP/bin/php/php8.3.1/php.exe' npm run lint:php:native
```

Путь и версию замените на реально существующую папку в `C:\MAMP\bin\php\`.

## 4. PHPCS + WordPress Coding Standards

Если Composer установлен, из `dev-tools` выполните:

```bash
composer install
composer phpcs
```

Автоматическое исправление части стиля (сначала просмотрите diff):

```bash
composer phpcbf
```

PHPCS может показать много замечаний на уже существующем коде. Это не означает автоматически, что плагин сломан. Не применяйте `phpcbf` вслепую и проверяйте изменения через Git.

## 5. Что проверяют инструменты

- `php-parser` проверяет, может ли библиотека разобрать PHP-код. Это не полноценная замена PHP-интерпретатору.
- `php -l` проверяет синтаксис реальным PHP CLI, но не запускает WordPress и не проверяет логику.
- ESLint проверяет JavaScript на выбранные ошибки и потенциально проблемные места.
- Stylelint проверяет CSS по стандартным правилам с несколькими отключёнными правилами для совместимости с существующими стилями.
- PHPCS проверяет соответствие стандартам WordPress.

Ни одна из этих команд сама по себе не проверяет REST API, nonce, БД, отправку форм, cookie или юридическую корректность согласий. Для этого нужны функциональные тесты на локальном сайте.

## 6. Безопасный порядок работы

1. Сделайте резервную копию проекта или commit в Git.
2. Измените код плагина в `wp-content/plugins/wp-consent-manager`.
3. Запустите `npm run lint`.
4. При наличии PHP CLI запустите `npm run lint:php:native`.
5. Запустите `composer phpcs`.
6. Проверьте изменённые сценарии в браузере и REST API.

Папки `node_modules` и `vendor` остаются только в `dev-tools`; не загружайте их на сайт.
