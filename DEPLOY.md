# Deploy with git-ftp

## One time, on your PC
1. Install git-ftp (Git Bash, run as normal user):
   ```
   curl https://raw.githubusercontent.com/git-ftp/git-ftp/master/git-ftp -o "$(git --exec-path)/git-ftp"
   ```
   Check: `git ftp --version`
2. Set the connection (values from your hosting panel > FTP Accounts):
   ```
   git config git-ftp.url "ftp://YOUR_FTP_HOST/path/to/site"
   git config git-ftp.user "YOUR_FTP_USER"
   git config git-ftp.password "YOUR_FTP_PASSWORD"
   ```
   Use `sftp://host` if your host supports SSH. The password is stored in `.git/config`, which is never committed.
3. First upload (uploads everything not in `.git-ftp-ignore`):
   ```
   git ftp init
   ```
   Use `git ftp catchup` instead if the server already has the current files.

## This project's server (FTPS, explicit TLS, port 21)
Host `lhwp3421.webapps.net` (81.88.53.171), user `akram.bellir@mealboard.ldmgroupe-app.com`. The password is NOT stored in this file.
```
git config git-ftp.url "ftps://lhwp3421.webapps.net:21/"
git config git-ftp.user "akram.bellir@mealboard.ldmgroupe-app.com"
git config git-ftp.password "THE_PASSWORD"
git ftp init -vv        # or: git ftp catchup -vv  (if the server already has the current files)
```
If the TLS certificate is refused add `git config git-ftp.insecure 1`; if `ftps://` fails try `ftpes://`.
Look at the server's folders before the first `init` (`curl --ssl-reqd --user USER ftp://lhwp3421.webapps.net/`) so the URL points at the folder that holds `app/`, `public/`, `vendor/`, and use `catchup`, not `init`, if the site is already live. Note this FTP account is for `mealboard.ldmgroupe-app.com`; the live site is `meal.ldmgroupe.net`, so check it is the same folder.

## SFTP instead of FTP (recommended, encrypted)
Needs SSH/SFTP enabled on the host (port 22, or the port your host gives you). Check support: `curl -V` should list `sftp` under Protocols.

Password login:
```
git config git-ftp.url "sftp://YOUR_HOST:22/path/to/site"
git config git-ftp.user "YOUR_SSH_USER"
git config git-ftp.password "YOUR_SSH_PASSWORD"
```
Key login (no password stored):
```
ssh-keygen -t ed25519 -f ~/.ssh/mealboard_deploy      # then add mealboard_deploy.pub to the server's ~/.ssh/authorized_keys
git config git-ftp.url "sftp://YOUR_HOST:22/path/to/site"
git config git-ftp.user "YOUR_SSH_USER"
git config git-ftp.key  "$HOME/.ssh/mealboard_deploy"
git config git-ftp.pubkey "$HOME/.ssh/mealboard_deploy.pub"
```
Test the login first: `ssh YOUR_SSH_USER@YOUR_HOST` (add `-p PORT` if not 22). Then `git ftp init` / `git ftp push` work as below.

## Every deploy
```
git add -A && git commit -m "message"
git ftp push
```
Only files changed since the last deploy are uploaded.

## Notes
- `.env` is never uploaded (see `.git-ftp-ignore`). The server keeps its own `.env` with its own DB settings.
- `vendor/` is git-ignored, so git-ftp skips it. Upload it once by hand, or run `composer install --no-dev` on the server.
- After a deploy: `php artisan config:clear && php artisan view:clear && php artisan route:clear`.
- `git ftp push -vv` shows details if something fails; `git ftp show` shows the last deployed commit.
