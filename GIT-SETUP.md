# Putting KC Carpool under real version control (GitHub + VS Code)

This is a one-time setup. After it, the folder you already have open in
XAMPP (`C:\xampp\htdocs\xampp\carpool`) becomes a real git repository backed
up on GitHub, and you can open it in VS Code any time to browse history,
see diffs, or edit directly — with GitHub as the shared source of truth.

## What's already been prepared for you

- **`.gitignore`** — tells git to never track `db.php`, `admin_config.php`,
  `cron_config.php`, or `vapid_config.php`. Those four hold real
  passwords/secrets for this specific install (your database password, your
  admin login, your cron secret, and — once you set it up — your push
  notification keys). They must never end up in a GitHub repo, private or
  not.
- **`db.php.example`, `admin_config.php.example`, `cron_config.php.example`**
  — safe, placeholder-only copies of those same files. These *do* get
  committed, so that anyone who clones this repo fresh (including you, on a
  different machine) has a template to copy from and fill in.

Nothing else changed — no app files were touched for this.

## Steps (all inside VS Code — no command line needed)

1. **Open the folder.** In VS Code: `File → Open Folder…` →
   `C:\xampp\htdocs\xampp\carpool`.

2. **Open Source Control.** Click the branching icon in the left sidebar
   (or press `Ctrl+Shift+G`).

3. **Initialize Repository.** Click the "Initialize Repository" button.

4. **Check what's about to be tracked.** Before staging anything, glance
   down the list of changed files. You should **not** see `db.php`,
   `admin_config.php`, or `cron_config.php` in that list — the `.gitignore`
   should have already hidden them. If you do see any of them, stop and
   tell me before continuing.

5. **Stage and commit.** Click the `+` to stage all changes, type a commit
   message (e.g. "Initial commit"), and click the checkmark to commit.

6. **Publish to GitHub.** Click "Publish to GitHub" (VS Code shows this
   automatically once you've made a commit with no remote yet). Sign in
   with your GitHub account when prompted — this opens your own browser,
   you log in there, and VS Code never asks you to type a password or
   token into it directly. Choose whether the repository should be
   **public** or **private**, and confirm.

That's it — the code is now on GitHub, and VS Code's Source Control panel
will show you diffs and let you commit/push future changes with a couple of
clicks, no command line required.

## After you've published

Tell me the repository's GitHub URL (or just "done, it's public/private")
and I'll pick up from there — e.g. writing a GitHub Actions workflow so
pushes to GitHub automatically deploy to smartyonline.in, once we've
figured out how that host is administered (FTP/SFTP, cPanel, etc. — I'll
ask separately). Any real deploy credentials for that step get typed
directly into GitHub's own "Secrets" settings by you, never through me or
this chat.
