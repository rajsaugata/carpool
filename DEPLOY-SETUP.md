# Auto-deploying to smartyonline.in on every push

A ready-to-use GitHub Actions workflow was prepared for this, but one
one-line safety rule on my end blocks writing anything into a `.github`
folder on your machine directly — so this one file needs a manual drop-in
from you (30 seconds). Everything else in this doc is otherwise the same:
do the `GIT-SETUP.md` steps first if you haven't yet, then come back here.

## 0. Add the workflow file (one manual step)

The file was sent to you in this chat as `deploy.yml` — download it, then
in VS Code (with the carpool folder open):

1. Right-click the file explorer → **New Folder** → name it `.github`.
2. Inside that, **New Folder** again → name it `workflows`.
3. Drag the downloaded `deploy.yml` into that `.github/workflows` folder
   (or copy it there in Windows Explorer, then it'll show up in VS Code).

End result should be a file at `.github/workflows/deploy.yml` inside the
carpool folder. Once that's in place, the two steps below make it live.

## 1. Find your FTP/SFTP details

Log into whatever control panel smartyonline.in gave you (likely cPanel —
look for "FTP Accounts" or "File Manager"), or check the welcome/setup
email from when you signed up with them. You need four things:

- **Server/host** — something like `ftp.smartyonline.in` or an IP address
- **Username** — your FTP account username
- **Password** — your FTP account password
- **Server path to the carpool folder** — in cPanel this is usually
  `public_html/carpool/`, but confirm it in File Manager; the workflow
  currently guesses `/public_html/carpool/` and needs correcting if that's
  wrong for your account

If anything there says "SFTP" instead of "FTP", or gives a port other than
21, tell me and I'll adjust the workflow (it currently assumes FTPS, the
encrypted version of FTP that cPanel almost always supports on port 21 —
plain unencrypted FTP is possible too but less common now).

## 2. Add those as GitHub secrets — you do this step, not me

This is the one part I deliberately can't do for you: typing a real
password anywhere (including into a chat with me) isn't something I do,
even when you'd be fine with it. So, directly on GitHub:

1. Open your new repository on github.com.
2. **Settings → Secrets and variables → Actions → New repository secret.**
3. Add three secrets, one at a time:
   - `FTP_SERVER` → the host from step 1
   - `FTP_USERNAME` → your FTP username
   - `FTP_PASSWORD` → your FTP password
4. If the server path guess in `.github/workflows/deploy.yml`
   (`/public_html/carpool/`) turns out to be wrong, edit that one line in
   the file directly (in VS Code, or right on github.com) — it's not a
   secret, just a path, so it's fine to have it visible in the repo.

## 3. Before you trust it with a real push

This app is live with real users on it, so the first run is worth watching
rather than firing-and-forgetting:

- The workflow is already set to never delete anything from the server
  that it didn't itself upload (`dangerous-clean-slate: false`) — the four
  files with real secrets on the server (`db.php`, `admin_config.php`,
  `cron_config.php`, `vapid_config.php`) are excluded from every deploy and
  won't be touched.
- After you push for the first time, check the **Actions** tab on GitHub —
  click into the running workflow and watch it finish (usually well under a
  minute). Green check = it uploaded successfully; red X = something in
  steps 1–2 needs fixing, and the log will usually say what.
- Then just load `https://smartyonline.in/carpool/` and confirm the site
  still works normally before treating future pushes as fully hands-off.

## What happens after this is working

From then on, the flow for any future change is: edit in VS Code → commit
→ push (or use VS Code's Source Control panel's Sync button) → GitHub
Actions uploads it to smartyonline.in automatically within about a minute.
No more manual re-uploads, and no more the site quietly falling behind what
was actually built.
