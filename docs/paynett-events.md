# Connect Paynett Events

Deploy the Paynett Events and Invoice Ninja backends together with the updated Invoice Ninja clients. Run the database migrations when upgrading from a version without the integration. Set `PAYNETT_EVENTS_URL` on the Invoice Ninja server to the planner’s HTTPS installation URL. Refresh Laravel’s config cache if the deployment uses one.

In the Paynett Events workspace, enable the Events module and connect the corresponding Invoice Ninja company under **Settings → Integrations**. In the same settings screen, open **Paynett Events API key**, select **Create event API key**, and copy the key when it appears. You can also issue a key from the planner backend directory:

```sh
php artisan invoice-ninja:event-key <workspace-uuid>
```

In Invoice Ninja, switch to the matching company and paste the generated key in the **Paynett Events** section under **Settings → Company Details → Details**. Once connected, manage the key in the **Paynett Events** tab. Invoice Ninja verifies that the planner workspace's saved Invoice Ninja token belongs to the current company and stores the Paynett Events key encrypted. Repeat for each company you want to connect.

Open a saved invoice or quote and find the **Paynett Events** field alongside the document number. It shows the events linked in the planner. In the Flutter app, the link also appears on the document overview. Users with edit permission can use the document editor to search events, move the link, or unlink the document. Each event can hold one invoice and one quote. Linking changes take effect immediately in the planner, without saving the document.

You can rotate or revoke a key under **Settings → Integrations** in Paynett Events. After rotation, replace the key in Invoice Ninja. The terminal command issues a new key in place of any existing key. Add `--revoke` to revoke it.

If someone changes the event link while you are editing, refresh the link and check the current event before trying again.
