# Capstone Defense Guide (plain language)

[Back to index](README.md)

This guide explains the corrected Fleet-V2 system in simple terms. It also says exactly what is proven and what still has to be checked on the live server.

## 1. Where is the data stored?

- Fleet-V2 keeps its records in a **relational database**: vehicles, drivers, reservations, trips, fuel, maintenance, audit logs and more, in 56 tables.
- The **program code** is kept on GitHub. The **running system** is a Docker container described as running on HostForge.
- The database is **not** inside the source code folder. The code connects to it with settings that are kept secret on the server.
- **What we cannot yet say:** the exact database product and version, the server location, and the backup schedule. These must be read from the HostForge account by the system owner. We will not guess them.

## 2. How is the data protected?

| Question | Short answer |
|---|---|
| Who can see what? | Six roles: IT Admin, Fleet Manager, Dispatcher, Maintenance, Department Head and Driver. The **server** checks every request; hiding buttons is not the protection. |
| Are passwords stored safely? | Yes. They are **hashed** with bcrypt, which cannot be turned back into the password. |
| Can someone change records without a trace? | Important actions are written to an **audit log** with who, what, when and from where. Passwords never appear in it. |
| Are reports protected? | Exporting needs your **account password** again, is rate-limited and is audited. PDFs can get an **extra file password**. That protection is applied in the browser and has known limits. |
| Is the database encrypted? | Sensitive Finance receipts are encrypted by the application. Whether the database disk and connection are encrypted depends on HostForge, and **that is still to be verified**. |
| Is it safe from SQL injection? | Queries use bound parameters. A review of every raw SQL line found no user input placed directly into SQL. |

## 3. Backups and recovery

- **What should be backed up:** the database, the uploaded files (photos, trip proofs, receipts), and, **kept separately**, the secret keys.
- **What we propose:** regular backups with checksums, a copy stored off-site, and a restore test.
- **How a restore works:** restore into a **separate test database first**, check it, and only then decide whether to switch. Never restore blindly over live data.
- **Honest status:** no backup job exists in the code. Whether HostForge takes backups is **pending verification**.

## 4. "Is the dispatching AI?"

Say it this way:

> "Fleet-V2 uses **rule-based decision support**, not a trained machine-learning model."

1. **Safety rules always apply.** A driver must hold a valid license for the trip date, the right license code and transmission authorization, a Professional license for ambulances, and must not have a schedule conflict. Unsafe pairs are rejected.
2. **An optional recommendation**, switched off by default, ranks only the safe pairs. It uses a documented 60-point score: distance, current assignment, traffic ETA, fuel or battery level, vehicle type and maintenance. Without live traffic the highest reachable score is 45.
3. **The dispatcher decides.** The system checks the chosen pair again before dispatching.
4. **Machine learning is future work.** A query that checks whether there is enough clean history has been prepared but not run. Gemini is **not connected**.

## 5. What was corrected

| Panel topic | What changed |
|---|---|
| Dashboard | Real charts with period filters, limited by role |
| Brand-new vs second-hand maintenance | First-service and periodic plans by date **or** kilometres, whichever comes first; daily reminders |
| Weekly/monthly preventive maintenance | Intervals of N weeks or months, month-end safe, scheduled reminders |
| Registration (new and second-hand) | Registration expiry for every vehicle; OR/CR, MV file, engine, chassis and conduction sticker records; 60/30/7-day reminders; identifiers hidden from other screens |
| Fuel efficiency | Full and partial fill tracking; measured km/L only between full tanks; odometer cannot go backwards |
| Potential increase of fuel cost | Price trend, "what if" price scenarios, and comparison with the budget |
| Driver criteria | Eligibility is checked again at dispatch time, against the planned trip end |
| Reports | Stronger export confirmation, safer CSV, accurate audit labels |

## 6. What is still pending (be ready to say this)

1. Checking the screens in a real browser on a staging server.
2. Testing the database changes on MySQL or MariaDB (tests ran on SQLite).
3. Confirming the database type, version, location, encryption and backups on HostForge.
4. Confirming that the daily reminder scheduler is running in production.
5. Merging this work with the main branch and with the separate Clinical 2 work.

## 7. Safe demonstration ideas

- Log in as different roles and show that forbidden pages return "403 Forbidden".
- Show a driver with the wrong license code being rejected.
- Create a brand-new vehicle with a first-service plan and show its due date and due kilometres.
- Show the fuel projection with a "+₱5 per liter" scenario.
- Export a CSV report after password confirmation, then show the audit-log entry.
- Demonstrate a backup and restore on a **throwaway database with sample data**, never production.
