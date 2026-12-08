# Docs

| Path | What it is |
|---|---|
| `SETUP-GUIDE.md` | Install and admin guide for the plugin (same file ships inside the plugin zip). |
| `preview/bdaci-portal-preview.html` | The clickable portal preview shown to BDACI (copy of the hosted preview page). |
| `client/BDACI-Portal-Requirements-Blueprint-v1.3.pdf` | Client requirements deck, Nov 30 2026 (44 pages). |
| `client/BDACI-Portal-Requirements-Blueprint-v1.2.pdf` | Earlier client deck, Nov 20 2026. |
| `client/BDACI-Board-Portal-Client-Presentation.pptx` | PowerPoint client presentation for board members (non-technical). |
| `client/Client-QA.md` | Running list of questions and answers with BDACI. |
| `client/BDACI-Portal-Content-Checklist.xlsx` | Content collection workbook sent to BDACI. |
| `requirements/Board-Portal-original-requirements.docx` | The original requirements document. |
| `mockups/` | Screenshots and mockups by version (`v211-*` viewer and sign-off, `v2112-*` signature default, `v212-*` remembered browser, saved signature, Activity Log page, upload titles, `v213-*` meeting invite email, confirm page, Who is invited and Invites & replies, `v214-*` meeting record (attendance, motions, action items, before-the-meeting box, admin record screen), `v215-*` Meetings and Meeting Records pages with pop-up forms, `v216-*` Agenda & minutes panel, pop-ups and the generated agenda/minutes PDF pages, `v217-*` the redesigned sign-in page, `v2171-*` the same page with the built-in photo; desktop and phone). |

## Handoff

- Plugin source: `plugin/bdaci-portal-access` (current version in the root README). Releases are published from `main` by `.github/workflows/release.yml`; sites update themselves from them.
- Tests: `tests/` (see `tests/README.md`). The seeded dev kit (SQLite WordPress test site) is kept outside this repository because it holds test passwords.
- The developer handoff document (architecture, data model, testing, launch checklist) is kept outside this repository.
- This repository is meant to be private. Never commit real BDACI board documents, member data or passwords.

Client-facing material (decks, preview) presents the portal as designs. Do not send BDACI the plugin zip, the dev kit, this repository or the developer handoff.
