# Tickets by email, and files on tickets

Both are in the admin area under **Settings → Ticket email and files**.

## Files on tickets

Clients and staff can attach up to 5 files to a new ticket or a reply. It is on from the start; switch it off or
change the largest file size (10 MB unless you change it) on the settings page.

- **Allowed**: pictures (JPG, PNG, GIF, WebP), PDF, text, ZIP and office files. Nuvabill looks at what is inside a file,
  not only at its name. It does not scan for viruses, so be as careful with a client's file as with any email.
- **Private**: files are stored outside the public folder. Only the client who owns the ticket and staff who can answer
  tickets can open them.
- **Limit**: a client can send up to 100 MB a day.
- **Server limit**: PHP has its own limits, `upload_max_filesize` and `post_max_size`. The settings page shows what your
  server takes. With Nginx, also check `client_max_body_size`.
- **Privacy**: **Erase personal data** on a client's page deletes their files too.

Files are in `storage/app/private/ticket-attachments`. Include that folder in your backups.

## Tickets by email

Clients write to your support address and a ticket opens. They answer a ticket email and the reply is added to the
ticket, with the files they attached.

### What you need

1. **A mailbox only for support**, such as `support@example.com`. Do not use one you also read yourself: Nuvabill marks
   the emails it turns into tickets as read. It never deletes an email.
2. **IMAP access** with SSL/TLS (port 993) or STARTTLS (port 143). In cPanel, create the mailbox under **Email Accounts**,
   then **Connect Devices** shows the server name. Use the full address as the username.
3. **The [cron job](installation.md#the-cron-job)**. New emails are read every minute.

Then fill in the mailbox on the settings page and choose **Connect mailbox**. Nuvabill signs in once to test it. Emails
that are already there stay as they are.

| Mail service | Works | Note |
|---|---|---|
| cPanel, DirectAdmin, Plesk and most hosts | Yes | The certificate must be valid for the server name you type |
| Gmail and Google Workspace | Yes | `imap.gmail.com`, port 993, with an [app password](https://support.google.com/accounts/answer/185833) |
| Microsoft 365 and Outlook.com | No | Microsoft no longer takes a password for IMAP. Forward the address to a mailbox on another host |

Once connected, ticket emails to clients ask for answers at the support address, so clients can simply press reply.

### How the sender is checked

Anyone can write any name in the "From" line of an email, so that line alone is not enough. An email counts when it
comes from a client's address and one of these is true:

- it answers a ticket email that Nuvabill sent to that client, or
- it carries a valid DKIM signature from the client's own mail domain. Gmail, Outlook, iCloud, Yahoo and most
  companies sign their email.

If the sender cannot be confirmed, no ticket opens. The email stays unread in the mailbox, and the sender gets a short
note, at most once a day, with a link to open the ticket on your site.

### What is skipped

Emails from addresses with no client account, closed accounts, automatic answers and newsletters, emails sent by the site
or staff, emails over 25 MB, and more than 20 emails an hour from one client. **Latest emails** on the settings page shows
what happened to each one. Files that are not allowed are left out, and the ticket names them.

Staff answer in the admin area. An answer that staff send by email is not added to the ticket.

If the mailbox stops working, for example after a password change, the settings page and the admin dashboard say so.
