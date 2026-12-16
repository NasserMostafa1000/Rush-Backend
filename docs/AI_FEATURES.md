# AI features (hidden)

The AI features are hidden from the dashboard but all their code is still in place.

## Bring them all back at once

On the server, add this line to `/opt/rush-backend/.env`:

```
RUSH_ADMIN_AI=true
```

Then run:

```
sudo -u rushweb php artisan optimize:clear
systemctl restart rush-octane
```

This one setting controls all of these together:

- The floating **Ask AI** (اسأل الذكاء الاصطناعي) button on every dashboard page.
- On the drivers page: the **Check documents with AI** action (one driver or many), the **AI** column in the table, and the AI check section in driver details.

The document check also needs `DINDEX_API_KEY` set in `.env`.

To hide them again, remove the line or set `RUSH_ADMIN_AI=false`, then run the same two commands.

## Customer app

The **AI** button in the customer app is controlled separately. To bring it back, set `enabled` to `true` in `delivery_app/lib/shared/widgets/ai_assistant_button.dart`, then make a new build.
