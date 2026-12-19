# LeadNest

A CRM that runs as a WordPress plugin, built for small online shops that sell through Instagram, Facebook and WhatsApp. All messages land in one inbox, every lead goes into a pipeline, and the data stays in the shop's own WordPress database.

![Unified inbox](screenshots/unified-inbox.png)

## What it does

- **Unified inbox:** Instagram, Messenger, WhatsApp and website chat in one list, with quick replies and assignment
- **Pipeline:** a drag-and-drop kanban board with multiple pipelines
- **Contacts:** search, filters, tags, CSV import and export, and a full timeline for each person
- **Forms:** a form builder that sends leads straight into a pipeline stage
- **Products and tracked links:** a tracked link per product and channel, showing which post brought which lead
- **Automations:** a visual When → If → Then builder with waits, run logs and ready-made templates

## Tech

WordPress plugin in PHP, React admin screen, WordPress REST API, MySQL. End-to-end tests with Playwright.

## Screenshots

| | |
|---|---|
| ![Reply from the CRM](screenshots/reply-from-crm.png) | ![Form builder](screenshots/form-builder.png) |
| ![Product stats](screenshots/products-stats.png) | ![Lead timeline](screenshots/lead-timeline.png) |

## About this repository

The full plugin is private. This repository holds a selection of the code. A demo is available on request.

| File | What it shows |
|---|---|
| `AutomationEngine.php`, `ActionRunner.php` | Runs automations, including waits resumed by the scheduler |
| `InboxService.php` | One inbox for every channel |
| `LeadService.php`, `FormSubmissionService.php` | Turning messages and form submissions into contacts and deals |
| `TrackingService.php` | Attributing leads to the product link they clicked |
| `ContactsController.php` | REST API for contacts |
| `Timeline.js`, `Thread.js`, `PipelineScreen.js`, `AutomationEditor.js` | React screens |
