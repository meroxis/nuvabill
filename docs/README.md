# Nuvabill documentation

Nuvabill is a free, open-source billing, automation and support platform for hosting companies: a WHMCS alternative.
These pages cover running your own copy. The same guides, and the developer and API guides, are also on
[nuvabill.com/docs](https://nuvabill.com/docs/).

| Guide | What it covers |
|---|---|
| [Installation](installation.md) | Server requirements, the one-line installer, installing on shared hosting, the cron job |
| [Configuration](configuration.md) | Company details, currencies, taxes, email, automation, security, proxies and the client IP address, languages, look and feel |
| [Control panels and VPS](integrations/servers.md) | cPanel & WHM, DirectAdmin, Plesk, Proxmox VE, Virtualizor, dedicated servers, and CyberPanel, HestiaCP, VirtFusion, SolusVM, Hetzner Cloud and Hetzner Dedicated from the Marketplace; the client server panel and console; notes for module authors |
| [Marketplace](marketplace.md) | Connect to marketplace when Cloudflare stops your server, and the Cloudflare token for the store operator |
| [Resource options](resource-options.md) | Sliders for extra CPU, RAM, disk, IP addresses and more: prices per step, changes on live services, and how they reach the server |
| [Dedicated servers](hardware.md) | Selling your own machines: stock, the disk wipe before resale, power control with the Dedicated Server Power add-on, and hooks for add-ons |
| [Payment gateways](integrations/payment-gateways.md) | Stripe, PayPal, FIB, FastPay, Wayl, bank transfer |
| [Domain registrars](integrations/domain-registrars.md) | ResellerClub, Namecheap, Enom, OpenSRS |
| [Migrating from WHMCS](whmcs-migration.md) | What the importer copies, configurable options, what it leaves out, and a safe switch-over plan |
| [Moving from Blesta, FOSSBilling or Paymenter](importing.md) | The dry run, what each importer copies, and what to do after the import |
| [AI help](ai-help.md) | Reply drafts, two-way ticket translation, summaries and product texts with Claude and your own key; spending limit and privacy |
| [Telegram and WhatsApp](chat-apps.md) | Invoices, reminders and ticket replies in chat apps, WhatsApp by QR code or your own Meta app, message templates, client commands, tickets from chats |
| [Ticket email and files](ticket-email-and-files.md) | Files on tickets, and tickets opened and answered by email: the mailbox you need, how the sender is checked, what is skipped |
| [Admin phone app](phone-app.md) | Install the admin area on a phone, the Today screen, and push alerts for orders, payments and tickets |
| [Automatic payments](automatic-payments.md) | Saved cards and PayPal accounts, renewals charged by themselves, wallet first, retries, notices and PayPal vault setup |
| [Automations](automations.md) | "When this happens, do that": templates, starting points, conditions, steps, Try it and the runs log |
| [Search engines](search-engines.md) | Titles and descriptions, sitemap, robots.txt, prices on Google, language links and link previews |
| [FAQ](faq.md) | License, White-label License, updates, backups, security and more |

More:

- [REST API](https://nuvabill.com/docs/api/): `/api/v1` for clients, services, invoices, payments, products, orders and tickets
- [Developer guide](developers/README.md): build themes, order forms, add-ons, payment gateways, server modules and
  registrars, and sell them on the marketplace
- [Changelog](../CHANGELOG.md) and [roadmap](../ROADMAP.md)
