# Connect Paynett Events

Deploy the Paynett Events and Invoice Ninja backends together with the updated Invoice Ninja clients. Run the database migrations when upgrading from a version without the integration. Set `PAYNETT_EVENTS_URL` on the Invoice Ninja server to the planner’s HTTPS installation URL. Refresh Laravel’s config cache if the deployment uses one.

In the Paynett Events workspace, enable the Events module and connect the corresponding Invoice Ninja company under **Settings → Integrations**. From the planner backend directory, issue an API key for that workspace:

```sh
php artisan invoice-ninja:event-key <workspace-uuid>
```

In Invoice Ninja, switch to the matching company and paste the generated key under **Settings → Company Details → Paynett Events**. Invoice Ninja verifies that the Planner workspace's saved Invoice Ninja token belongs to the current company and stores the Paynett Events key encrypted. Repeat for each company you want to connect.

Open a saved invoice or quote and find the **Paynett Events** field. It shows the events linked in the planner. In the Flutter app, the link also appears on the document overview. Users with edit permission can use the document editor to search events, move the link, or unlink the document. Each event can hold one invoice and one quote. Linking changes take effect immediately in the planner, without saving the document.

Issuing a new key replaces the existing workspace key. After rotation, replace the key in Invoice Ninja. To revoke a planner key, run the same command with `--revoke`.

If someone changes the event link while you are editing, refresh the link and check the current event before trying again.
