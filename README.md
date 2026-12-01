# CourtConnect Cyberpunk Edition

A student sports booking app with a neon cyberpunk visual theme across the player and manager screens. The home page includes the hero, court search, and open-play listings as sections on one page. The front end is Bootstrap with inline JavaScript in `index.html`; PHP endpoints are in `api/index.php`.

## Included workflows

- Player registration and sign in, profile editing, venue and court search, rentals, open play roster joins/leaves, booking history, and receipts.
- Facility manager venue and court management, open play scheduling, unavailable-time blocking, and rental review.

## Database

`config.php` connects to SQL Server instance `CONNOR\\SQLEXPRESS01` and the existing `webdev` database. The app reads and writes its `CC_` prefixed tables there. Your current setup has already created those tables in SSMS. The app's account data is stored in `CC_Users`; it does not use the existing coursework account tables.

The connection uses Windows Integrated Authentication. Apache's Windows account needs permission to connect to SQL Server and access `webdev`. XAMPP must have the PDO_SQLSRV extension enabled.

## Run in XAMPP

1. Extract or copy these project files into the desired folder under `C:\xampp\htdocs`.
2. Start Apache in the XAMPP Control Panel. Keep the SQL Server service running.
3. Visit `http://localhost/<your-folder-name>/` in a browser.

## Accounts and sign-in

This package does not include seeded demo users, so `player@example.com` and `manager@example.com` with password `password` may not exist in your `webdev` database or may have incompatible password hashes. To create a working account, open `http://localhost/<your-folder-name>/#register`, enter a name, a new email, and a password with at least 8 characters, then choose **Player** or **Facility manager**. Registration stores the password using PHP's password hashing and signs you in automatically. Use an email address that is not already in `CC_Users`.

## Venue pictures

Before using venue images, run this once in SSMS on the `webdev` database:

```sql
IF COL_LENGTH('dbo.CC_Venues', 'ImageURL') IS NULL
    ALTER TABLE dbo.CC_Venues ADD ImageURL NVARCHAR(500) NULL;
```

Managers can then enter either a direct `https://` image link or a project-relative path such as `assets/venues/my-court.jpg` in **Manage Venue**. For a local picture, create `assets/venues`, copy the image there, and enter its path. The image is optional; cards show a neon placeholder if it is blank.

## Notes

- No `app.js` is used; the browser behavior is written inline in `index.html`.
- This is a local classroom project. It records booking amounts as receipt details and does not process payments.
