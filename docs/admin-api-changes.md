# Admin console API changes

Base URL: `{API_URL}/api/v1`. Every endpoint below needs `Authorization: Bearer <token>` and `Accept: application/json`, and returns the usual `{ success, message, data, errors }` envelope.

Summary:

1. Admins can play a member's video and read its comments without adding a view or emailing the owner.
2. Admins can no longer see the super admin, in the list or on the detail page.
3. The super admin decides, per admin, whether that admin manages **all** members or only **assigned** members.
4. Every user row has a new `added_by` field (self registered, added by admin, or added by super admin), and admins can add users.

---

## 1. Watching a member's video in the admin console

### New: `GET /admin/videos/{uuid}`

Returns everything the admin video page needs in one call. It does **not** record a view and does **not** send any email.

Query: `days` (1–365, default 30) sets the period for `insights.series`.

```json
{
  "data": {
    "video": {
      "id": 41, "uuid": "9b1c…", "title": "Sprint demo", "description": null,
      "status": "ready", "privacy": "private", "is_password_protected": false,
      "thumbnail_url": "https://…", "playback_url": "https://…", "download_url": "https://…",
      "duration_seconds": 312, "size_bytes": 48234496,
      "views": 57, "favorites": 3, "comments_count": 2, "shares_count": 1,
      "last_viewed_at": "2026-12-10T04:12:00.000000Z",
      "created_at": "…", "updated_at": "…", "deleted_at": null,
      "owner": { "id": 3, "name": "Muhammad Usman", "email": "usman@example.com" }
    },
    "share_url": "https://app.clipnudge.com/share/9b1c…",
    "comments": [
      {
        "id": 10, "comment": "Nice", "timestamp_seconds": 3,
        "author": { "type": "user", "id": 7, "name": "Ali", "email": "ali@example.com" },
        "created_at": "…"
      },
      {
        "id": 11, "comment": "Hi", "timestamp_seconds": 9,
        "author": { "type": "guest", "id": null, "name": "Visitor", "email": null },
        "created_at": "…"
      }
    ],
    "shares": [
      { "share_uuid": "…", "is_active": true, "is_password_protected": false, "expires_at": null, "created_at": "…" }
    ],
    "insights": {
      "video_uuid": "9b1c…", "total_views": 57, "unique_views": 40, "period_days": 30,
      "series": [ { "date": "2026-12-09", "views": 4, "unique_views": 3 } ]
    }
  }
}
```

- Comments are sorted by `timestamp_seconds`. Use it to place markers on the player timeline.
- The admin can play private and disabled videos here.

**Frontend changes**

- Admin video page: load the video with `GET /admin/videos/{uuid}`. Do **not** use `GET /videos/{uuid}` or `GET /videos/{uuid}/comments` there.
- Do **not** call `POST /videos/{uuid}/views` from the admin player.

### Changed: `POST /videos/{uuid}/views`

As a safety net, views sent with an admin or super admin token are ignored, unless the admin owns the video. The endpoint returns **200** instead of 201:

```json
{ "success": true, "message": "Views from admin accounts are not recorded.",
  "data": { "view_id": null, "is_unique_viewer": false, "recorded": false } }
```

Normal views still return **201** and now include `"recorded": true`. If you only check `success`, nothing breaks.

This also applies when an admin watches someone's video through a normal share link: it is not counted.

---

## 2. Admins cannot see the super admin

For an **admin** account (not the super admin):

- `GET /admin/users` never includes the super admin row, and `counts.super_admins` is 0.
- `GET /admin/users/{id}` and `GET /admin/users/{id}/videos` for the super admin return **403** `"You do not have access to this user."`
- `GET /admin/stats` and `GET /admin/videos` leave out the super admin's account and videos.

**Frontend change:** a deep link to a user the admin can't see gets a 403. Show the `message` and offer a link back to the list.

---

## 3. Admin access scope: all members or assigned members

Every **admin** has an `admin_scope`, which the super admin sets:

| `admin_scope` | The admin can see and manage |
| --- | --- |
| `all` (default) | Every user except the super admin |
| `assigned` | Themselves, members they added, and members the super admin assigned to them |

The scope applies everywhere: users list and tab counts, user detail, user videos, `/admin/videos`, `/admin/videos/{uuid}`, `/admin/stats`, and every action. A user outside the scope gets **403** `"You do not have access to this user."` (videos: `"You do not have access to this video."`).

### New: `PUT /admin/users/{id}/scope` (super admin only)

```json
{ "admin_scope": "assigned" }
```

Returns `data.user` (the updated row). Returns 422 if `{id}` is not an admin, and 403 if the caller is not the super admin.

### New: `GET /admin/users/{id}/assigned-members`

Lists the members this admin is responsible for: assigned by the super admin, or added by the admin.

```json
{
  "data": {
    "admin_scope": "assigned",
    "members": [
      { "id": 12, "name": "Hassan Raza", "email": "…", "role": "member", "...": "same row as the users list",
        "assignment": { "assigned": true, "assigned_at": "2026-12-10T07:00:00.000000Z", "added_by_this_admin": false } }
    ]
  }
}
```

### New: `PUT /admin/users/{id}/assigned-members` (super admin only)

Send the **full** list. Members not in it are unassigned, and `[]` removes all.

```json
{ "member_ids": [12, 15, 19] }
```

Returns the same shape as the GET. Returns 422 `errors.member_ids` if any id is not a member.

Notes:

- Members an admin **added** always count as theirs. They don't need to be assigned, and they can't be unassigned.
- Role changes keep assignments. Demoting an admin to member keeps their `admin_scope` and assigned members stored, and making them admin again restores both exactly. An assigned member promoted to admin drops out of their admins' lists and `assigned_admins`, and comes back when demoted. While a role doesn't match, those assignments are simply not shown or applied.

### Changed: `GET /admin/users/{id}` (user detail)

New `data.management` block:

```json
// for an admin
"management": { "admin_scope": "assigned", "assigned_members_count": 3, "added_members_count": 2 }

// for a member
"management": { "assigned_admins": [ { "id": 5, "name": "Mansoor Alam", "email": "…" } ] }

// for the super admin
"management": []
```

**Frontend changes (super admin only):** on an admin's detail page, add:

- an **Access** toggle, "All members" or "Assigned members only", that calls `PUT /admin/users/{id}/scope`
- an **Assigned members** multi-select. Load the current list with `GET …/assigned-members`, pick from `GET /admin/users?role=members`, and save with `PUT …/assigned-members`.

Hide both for admins. `permissions` contains `users.assign-role` only for the super admin.

---

## 4. "Added by" column, and adding users

### Changed: every user row

Every row now has these two fields. A row is the object returned in the users list, `data.user` of the detail page, and `data.user` of every action.

```json
"added_by": {
  "type": "self",                    // "self" | "admin" | "super_admin"
  "label": "Self registered",        // "Self registered" | "Added by admin" | "Added by super admin"
  "user": null                       // { "id", "name", "email" } of who added them; null if self registered or that admin was deleted
},
"admin_scope": null                  // "all" | "assigned" for admins, null for everyone else
```

Suggested cell: show `label`, and below it `user.name` / `user.email` when `user` is not null. This replaces the mockup's "Invited by" column.

### Changed: `GET /admin/users`

- New filter `added_by=self|admin|super_admin`.
- `data.counts` has two new keys: `self_registered` and `added_by_admins`.

### New: `POST /admin/users` (admin and super admin)

```json
{ "name": "Sara Khan", "email": "sara@example.com", "password": "optional-min-8", "role": "member" }
```

- `password` is optional. If you leave it out, the user is emailed a link to set their own password, and `data.password_email_sent` is `true`.
- `role` is `member` (default) or `admin`. Only the super admin can send `admin`; an admin gets 403.
- The new user's `added_by` is the signed-in admin. For an admin with scope `assigned`, the new member appears in their list automatically.
- Returns **201** with `data.user` (the row) and `data.password_email_sent`. A taken email returns 422 on `errors.email`.

**Frontend change:** add an **Add user** button on the users page. Show it when `permissions` includes `users.create`. The **Role** select appears only for the super admin.

---

## New permission

`users.create` is new. Admins and the super admin have it, and it appears in `user.permissions` from `/auth/me` once the backend has been migrated.

## Endpoint summary

| Method | Path | Status | Who |
| --- | --- | --- | --- |
| GET | `/admin/videos/{uuid}` | New | Admin, super admin |
| POST | `/videos/{uuid}/views` | Changed: admin views not recorded, `recorded` flag | Anyone |
| POST | `/admin/users` | New | Admin (members only), super admin |
| PUT | `/admin/users/{id}/scope` | New | Super admin |
| GET | `/admin/users/{id}/assigned-members` | New | Admin, super admin |
| PUT | `/admin/users/{id}/assigned-members` | New | Super admin |
| GET | `/admin/users` | Changed: `added_by` and `admin_scope` on rows, `added_by` filter, new counts, super admin hidden from admins, scope applied | Admin, super admin |
| GET | `/admin/users/{id}` | Changed: `management` block, 403 outside scope or for the super admin | Admin, super admin |
| GET | `/admin/users/{id}/videos`, `/admin/videos`, `/admin/stats` | Changed: limited to what the admin can see | Admin, super admin |
| All user actions (edit, suspend, activate, reset email, sessions, delete) | Changed: 403 outside the admin's scope | as before |
