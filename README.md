# RoomVox

CalDAV-native room booking for Nextcloud. Rooms appear as bookable resources in any calendar app — no separate booking interface needed.

![Room overview](screenshots/rooms-overview.png)

## Features

- **CalDAV Resources** — Rooms show up in Nextcloud Calendar, Apple Calendar, Outlook, eM Client, Thunderbird
- **Auto-accept / Approval workflow** — Per-room setting: instant confirmation or manager approval
- **Conflict detection** — Automatic overlap checking, conflicting bookings are declined
- **Permission system** — Viewer / Booker / Manager roles per room, user and group based
- **Room groups** — Organize rooms into groups with shared permissions
- **Availability rules** — Restrict booking hours per room (e.g., weekdays 08:00–18:00)
- **Booking horizon** — Limit how far in advance rooms can be booked
- **Email notifications** — Booking confirmations, decline notices, approval requests with iCalendar attachments
- **Per-room SMTP** — Each room can have its own SMTP config (passwords encrypted via ICrypto)
- **Custom room types** — Define and manage room types (meeting room, studio, lecture hall, etc.)
- **Public REST API** — Bearer token API for external integrations (displays, kiosks, digital signage)
- **CSV Import/Export** — Bulk room management, with MS365/Exchange format support
- **Client compatibility** — Fixes for iOS (CUTYPE=INDIVIDUAL) and eM Client (LOCATION-only booking)
- **No database** — All configuration stored via Nextcloud's IAppConfig

## Screenshots

### Room Management
![Room overview with groups, search, and status columns](screenshots/rooms-overview.png)

### Booking Overview
![Booking management with stats, filters, and status](screenshots/bookings-overview-list.png)

### Room Browser (Calendar Integration)
![Visual room browser with building and facility filters](screenshots/bookroom-filter.png)

### Room Editor
![Room editor with capacity, type, location, and facilities](screenshots/rooms-edit.png)

### CSV Import
![CSV import preview with format detection and validation](screenshots/import-rooms.png)

### Email Notifications
![Booking confirmation email with Accept/Decline buttons](screenshots/confirmation-email.png)

## Requirements

- Nextcloud 32–34
- PHP 8.2+

## Installation

### From Nextcloud App Store

1. Go to **Apps** in your Nextcloud instance
2. Search for **RoomVox**
3. Click **Install**

### From Source

```bash
# Clone into Nextcloud apps directory
cd /var/www/nextcloud/apps/
git clone https://github.com/nextcloud/RoomVox.git roomvox

# Install PHP dependencies
cd roomvox
composer install --no-dev

# Build frontend
npm ci
npm run build

# Enable the app
sudo -u www-data php /var/www/nextcloud/occ app:enable roomvox
```

### Prerequisites

- **SMTP must be configured** in Nextcloud (Settings > Administration > Basic settings > Email server)
- **`sendInvitations`** must be enabled for iMIP calendar invitations:

```bash
sudo -u www-data php /var/www/nextcloud/occ config:app:set dav sendInvitations --value yes
```

## How It Works

1. **Admin creates rooms** via the admin panel (Settings > Administration > RoomVox)
2. **Rooms appear as bookable resources** in any CalDAV-compatible calendar app
3. **Users book rooms** by adding them to calendar events
4. **RoomVox handles everything** — scheduling, conflict detection, permissions, and notifications

## Technical Highlights

| Feature | Description |
|---------|-------------|
| CalDAV native | Rooms are standard CalDAV resources, compatible with any calendar app |
| Zero database | All data stored in Nextcloud's IAppConfig — no migrations needed |
| Smart scheduling | Priority 99 Sabre plugin handles iTIP before Nextcloud's default handler |
| Permission inheritance | Room groups share permissions with their rooms |
| Client fixes | Automatic workarounds for iOS and eM Client quirks |

## CalDAV Client Compatibility

| Client | Status | Notes |
|--------|--------|-------|
| Nextcloud Calendar | Full support | Optional visual room browser via calendar patch |
| Apple Calendar (macOS/iOS) | Full support | Auto-fix for CUTYPE=INDIVIDUAL |
| Microsoft Outlook | Booking supported | Via a CalDAV add-in such as CalDAV Synchronizer; no room availability in the Scheduling Assistant |
| Thunderbird | Full support | Via CalDAV account |
| eM Client | Full support | Auto-fix for LOCATION-only bookings |

## Development

```bash
npm run dev       # Development build
npm run watch     # Watch mode with auto-rebuild
npm run build     # Production build
```

## Documentation

Full documentation is available in the [docs/](docs/index.md) directory:

- [Documentation Hub](docs/index.md) — full documentation index
- [Getting Started](docs/getting-started.md) — Create your first room in 5 minutes
- [User Overview](docs/user/overview.md) — What RoomVox is, how rooms work
- [Booking Rooms](docs/user/booking-rooms.md) — Per-client booking guides
- [Admin Guide](docs/admin/guide.md) — Day-to-day administration
- [Installation](docs/deployment/installation.md) — Requirements + setup
- [Approval Workflow](docs/features/approval-workflow.md) — Tentative bookings and manager approval
- [Comparison vs. Calendar Resource Management](docs/features/comparison.md) — Feature comparison
- [Architecture](docs/architecture/overview.md) — Technical overview
- [API Reference](docs/architecture/api-reference.md) — REST API endpoints

## Audit log

RoomVox writes the following administrative actions to the admin audit log (app `admin_audit`); on Nextcloud 36 and later each entry also carries its operation id.

| Operation | When it is written |
|---|---|
| `roomvox.room.deleted` | A room is deleted |
| `roomvox.room_permissions.updated` | The permissions of a room are saved |
| `roomvox.room_group_permissions.updated` | The permissions of a room group are saved |
| `roomvox.room_feed.enabled` | The external calendar feed of a room is enabled or its secret is rotated |
| `roomvox.room_feed.disabled` | The external calendar feed of a room is disabled |
| `roomvox.api_token.created` | An API token is created |
| `roomvox.api_token.deleted` | An API token is deleted |
| `roomvox.settings.updated` | An Exchange setting (enabled, tenant id, client id, client secret) is changed |
| `roomvox.telemetry.enabled` | An administrator switches usage statistics on |
| `roomvox.telemetry.disabled` | An administrator switches usage statistics off |

## Translations

RoomVox is translated in VoxCloud's Weblate. New strings are first translated by AI (Claude) and then reviewed by people in Weblate. Translations reach this repository as pull requests and ship with the next release. Translation maintainer: Rik Dekker.

To fix or add a translation:

1. Download `translationfiles/<language>/roomvox.po` from this repository. For a language that isn't there yet, start from the template `translationfiles/templates/roomvox.pot`.
2. Edit it in a PO editor such as Poedit or Lokalize. Don't change the `msgid` lines. You can send back the whole file; we only use what changed.
3. Mail it to info@voxcloud.nl, or open a pull request. We take the file from the pull request, and you close it afterwards. Its checks may fail; that's expected.
4. Tell us once how you want to be credited: a name and a noreply address, such as your GitHub one.
5. If you checked translations without changing them, tell us which. We mark them as reviewed, under your name.

Spotted an error but don't want to edit the file? [Open an issue](https://github.com/nextcloud/RoomVox/issues).

## License

AGPL-3.0-or-later

## Authors

Sam Ditmeijer & Rik Dekker
