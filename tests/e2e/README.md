# End-to-end tests

They open the Ads Manager and check a real ad on the front end.

Run them against a **test** site with the Aegis theme, Aegis Dash and Aegis Ads
active. They create two ads and a page through the plugin's REST API and remove
them by ID when they finish. Ads go to the Trash, not out of the database.

```sh
npm install
npx playwright install chromium
WP_BASE_URL=https://aegis.local WP_USERNAME=... WP_PASSWORD=... npm run test:e2e
```

Covered: every Ads Manager view loads without a console error, an ad's form
shows the whole-ad link option, and a whole-ad link covers the ad on the front
end. Not covered yet: settings that need a saved form (one ad per campaign,
group fallback), Aegis Pro features, and network ads.
