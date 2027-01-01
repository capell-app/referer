# Using Referers

1. Open **Referrers** in the admin Marketing and Monitoring area.
2. Select one of the sites you look after.
3. Choose a period. Use **Custom dates** only for dates within the
   400-day daily retention period.
4. Select **Apply filters** to load the report, or **Refresh report** to clear
   the current cached result under a short refresh lock.

If the figures are not available, the report says so and keeps the cause out of
the screen. An empty report means that nobody came from another website in the
period.

**Arrivals** counts the visits that say where they came from. A typed address or
a bookmark does not, so those visits are not in the list.

The dashboard's **Where visitors came from** card shows the same for the last
30 days. Its **View all** link opens the full report.

## Troubleshooting

| What you see                  | What it means                                                       | What to do                                                                            |
| ----------------------------- | ------------------------------------------------------------------- | ------------------------------------------------------------------------------------- |
| The report is unavailable     | The counter tables could not be queried                             | Check database connectivity, package migrations, and the Referers health check        |
| The report is empty           | Nobody came from another website in the period                      | Choose a longer period. Pages a CDN answers itself and static exports are not counted |
| The Referrers page is missing | The package is not installed or the actor lacks the view permission | Confirm installation and grant `View:RefererPage` within the existing site scope      |
