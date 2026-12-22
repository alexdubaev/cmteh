window.STATE =
{
  "version": 2,
  "slug": "v5-seo-geo",
  "dir": "2026-12-22-v5-seo-geo--wip",
  "title": "СМ ТЕХНО V5 — тексты, бренды и SEO GEO",
  "mode": "semi",
  "depth": "normal",
  "tier": "T0",
  "briefFile": "2026-12-22-brief.md",
  "memoryFile": "../AGENTS.md",
  "memoryOwner": "user",
  "skillDir": "C:/Users/Alexandr/.codex/skills/autopilot",
  "baseCommit": null,
  "startedAt": "2026-12-22T22:19:41+03:00",
  "updatedAt": "2026-12-22T22:26:17+03:00",
  "finishedAt": null,
  "stages": [
    {
      "id": "preflight",
      "status": "done",
      "startedAt": "2026-12-22T22:19:41+03:00",
      "finishedAt": "2026-12-22T22:20:09+03:00"
    },
    {
      "id": "manifest",
      "status": "done",
      "startedAt": "2026-12-22T22:20:09+03:00",
      "finishedAt": "2026-12-22T22:20:37+03:00"
    },
    {
      "id": "briefing",
      "status": "done",
      "startedAt": "2026-12-22T22:20:37+03:00",
      "finishedAt": "2026-12-22T22:22:08+03:00"
    },
    {
      "id": "spec",
      "status": "done",
      "startedAt": "2026-12-22T22:22:08+03:00",
      "finishedAt": "2026-12-22T22:26:14+03:00"
    },
    {
      "id": "plan",
      "status": "active",
      "startedAt": "2026-12-22T22:26:14+03:00"
    },
    {
      "id": "build",
      "status": "pending"
    },
    {
      "id": "review",
      "status": "pending"
    },
    {
      "id": "final",
      "status": "pending"
    }
  ],
  "requirements": {
    "total": 18,
    "done": 0,
    "inTicket": 18,
    "inSpec": 0,
    "placeholder": 0,
    "deferred": 0,
    "dropped": 0
  },
  "tickets": [
    {
      "id": "01",
      "title": "Подбор деталей, условия покупки и поисковая разметка V5",
      "requirements": [
        "R01",
        "R02",
        "R03",
        "R04",
        "R05",
        "R06",
        "R07",
        "R08",
        "R09",
        "R10",
        "R11",
        "R12",
        "R13",
        "R14",
        "R15",
        "G01",
        "G02",
        "G03"
      ],
      "blockedBy": [],
      "wave": 1,
      "zone": [
        "Studio/opencart/"
      ],
      "review": "нет",
      "model": "сильная",
      "status": "pending",
      "retries": 0,
      "repairs": 0
    }
  ],
  "tests": null,
  "debt": {
    "placeholders": [],
    "assumptions": [],
    "emptyEnv": []
  },
  "additions": [],
  "coverage": {
    "found": 2,
    "fixed": 2,
    "deferred": 0,
    "items": []
  },
  "concerns": [],
  "blind": null,
  "beats": [
    "2026-12-22T22:19:41+03:00",
    "2026-12-22T22:20:09+03:00",
    "2026-12-22T22:20:36+03:00",
    "2026-12-22T22:20:37+03:00",
    "2026-12-22T22:21:19+03:00",
    "2026-12-22T22:22:08+03:00",
    "2026-12-22T22:26:12+03:00",
    "2026-12-22T22:26:14+03:00",
    "2026-12-22T22:26:15+03:00",
    "2026-12-22T22:26:16+03:00",
    "2026-12-22T22:26:17+03:00"
  ],
  "rev": 12,
  "waiting": null,
  "waits": [
    {
      "kind": "briefing",
      "from": "2026-12-22T22:21:19+03:00",
      "to": "2026-12-22T22:22:08+03:00"
    }
  ],
  "log": [
    {
      "t": "2026-12-22T22:19:41+03:00",
      "k": "init"
    },
    {
      "t": "2026-12-22T22:20:09+03:00",
      "k": "stage",
      "id": "manifest",
      "act": "start"
    },
    {
      "t": "2026-12-22T22:20:37+03:00",
      "k": "stage",
      "id": "briefing",
      "act": "start"
    },
    {
      "t": "2026-12-22T22:21:19+03:00",
      "k": "ask",
      "kind": "briefing",
      "note": "Условия для заказа ровно 30 000 ₽, телефоны и выпуск на тестовый домен"
    },
    {
      "t": "2026-12-22T22:22:08+03:00",
      "k": "answered",
      "kind": "briefing"
    },
    {
      "t": "2026-12-22T22:22:08+03:00",
      "k": "gate",
      "g": "G1",
      "ok": false,
      "open": 15,
      "total": 15
    },
    {
      "t": "2026-12-22T22:22:08+03:00",
      "k": "stage",
      "id": "spec",
      "act": "start"
    },
    {
      "t": "2026-12-22T22:26:12+03:00",
      "k": "gate",
      "g": "G2",
      "ok": true,
      "found": 2,
      "fixed": 2,
      "deferred": 0
    },
    {
      "t": "2026-12-22T22:26:14+03:00",
      "k": "stage",
      "id": "plan",
      "act": "start"
    },
    {
      "t": "2026-12-22T22:26:15+03:00",
      "k": "tier",
      "v": "T0"
    },
    {
      "t": "2026-12-22T22:26:16+03:00",
      "k": "tickets",
      "n": 1
    },
    {
      "t": "2026-12-22T22:26:17+03:00",
      "k": "gate",
      "g": "G3",
      "ok": true,
      "problems": 0
    }
  ],
  "reqList": [
    {
      "id": "R01",
      "text": "«заполнить все данные типа доставка»",
      "status": "in-ticket"
    },
    {
      "id": "R02",
      "text": "«о компании»",
      "status": "in-ticket"
    },
    {
      "id": "R03",
      "text": "«контакты»",
      "status": "in-ticket"
    },
    {
      "id": "R04",
      "text": "«и брать все твои сервисные пометки»",
      "status": "in-ticket"
    },
    {
      "id": "R05",
      "text": "«убрать все возможные упоминания об уточнениях»",
      "status": "in-ticket"
    },
    {
      "id": "R06",
      "text": "«и прочих нейрослопных паттернов»",
      "status": "in-ticket"
    },
    {
      "id": "R07",
      "text": "«Всю эту информацию можешь найти на сайте cmteh.ru»",
      "status": "in-ticket"
    },
    {
      "id": "R08",
      "text": "«более грамотным языком, так как бы это написал SEO профессионал так как бы это написал профессиональный копирайтер»",
      "status": "in-ticket"
    },
    {
      "id": "R09",
      "text": "«заполнить все данные о брендах»",
      "status": "in-ticket"
    },
    {
      "id": "R10",
      "text": "«не просто скопировать из интернета информацию о том что тогда то основана, и тд»",
      "status": "in-ticket"
    },
    {
      "id": "R11",
      "text": "«сделать еще и SEO составляющую»",
      "status": "in-ticket"
    },
    {
      "id": "R12",
      "text": "«с помощью  скила SEO geo, проверить все страницы на соответствие стандартам»",
      "status": "in-ticket"
    },
    {
      "id": "R13",
      "text": "«заголовки H1»",
      "status": "in-ticket"
    },
    {
      "id": "R14",
      "text": "«разметка»",
      "status": "in-ticket"
    },
    {
      "id": "R15",
      "text": "«проверит на будущую доступность для ИИ агентов»",
      "status": "in-ticket"
    },
    {
      "id": "G01",
      "text": "«Бесплатно от 30 000 ₽ включительно»",
      "status": "in-ticket"
    },
    {
      "id": "G02",
      "text": "«Основной +7 (911) 921-22-14, остальные дополнительные»",
      "status": "in-ticket"
    },
    {
      "id": "G03",
      "text": "«Да, выложить на test.cmteh.ru с сохранением noindex»",
      "status": "in-ticket"
    }
  ],
  "gates": {
    "G1": {
      "ok": false,
      "at": "2026-12-22T22:22:08+03:00",
      "open": 15,
      "total": 15
    },
    "G2": {
      "ok": true,
      "at": "2026-12-22T22:26:12+03:00",
      "found": 2,
      "fixed": 2,
      "deferred": 0
    },
    "G3": {
      "ok": true,
      "at": "2026-12-22T22:26:17+03:00",
      "problems": 0
    }
  },
  "result": null
}
