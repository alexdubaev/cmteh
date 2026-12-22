# Предложения для AGENTS.md · V5

## Где работает V5

На test.cmteh.ru с 22.12.2026 работает V5 с запретом индексации. Упоминание V2 как текущей версии в репозитории устарело. Сведения о выпуске и откате хранятся в `D:/codex/CMTEH.RU/versions.json` в разделе `versions.V5.hosting`.

Локальный сайт на порту 3196 использует `D:/codex/CMTEH.RU/Studio`. Правки в отдельном checkout сами туда не попадают. Перед проверкой в браузере полезно сверить обе копии. Запуск и обновление окружения описаны в `Studio/README.md`.

## Тексты и поисковая выдача

В `Studio/opencart/extension/cmteh/system/` метод `StorefrontPages::view()` собирает модель страницы. `StorefrontCopy.php` подставляет тексты из `storefront-copy.json` при чтении известных старых значений. Изменённые редактором поля CMS сохраняют приоритет. Вложенные разделы сравниваются целиком. `StorefrontSeo.php` отвечает за метаданные и JSON-LD, `Storefront::llms()` — за `/llms.txt`.

## Проверки в PowerShell

Из `Studio` проверяем подстановки и сохранность правок редактора. Без расширения PHP `mbstring` этот тест падает.

```powershell
$ex = php -r "echo dirname(PHP_BINARY);"
php -d "extension_dir=$ex/ext" -d extension=mbstring opencart/tests/storefront-copy.php
```

Из активной Studio при работающем сайте — `npm --prefix source test`. Для проверки контактов можно сверить исходный HTML и JSON-LD на [главной](http://127.0.0.1:3196/?studio=shift) с [llms.txt](http://127.0.0.1:3196/llms.txt) без JavaScript.

Из корня репозитория запускается существующая проверка перед публикацией.

```powershell
$env:CMS_SOURCE_ROOT = 'D:/codex/temp/cmteh-opencart-cms-reference-gate'
node scripts/verify-local.mjs
```

## Правка без автопилота

Сводка работы находится в `Studio/.autopilot/PROGRESS.md`. Перед ручной правкой можно сопоставить её с историей изменений нужного файла.

## История git

В сообщениях коммитов `Autopilot-Run` обозначает запуск, `Requirements` перечисляет связанные требования. Из корня репозитория так можно найти изменения по R04.

```powershell
git log --format='%h %s%n%b' --all-match --grep='^Autopilot-Run: 2026-12-22-v5-seo-geo$' --grep='^Requirements: .*R04' -- Studio
```
