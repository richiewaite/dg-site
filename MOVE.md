# Moving the site to another GoDaddy account

Work from top to bottom. Leave the old site running until the tests at the end pass.

**Folder names:** the public website folder is `httpdocs` on Plesk and `public_html` on cPanel. The steps say "the web folder" for both.

## 1. Check the hosting

- [ ] The new account needs hosting that runs PHP: GoDaddy hosting with **Plesk** or **cPanel** both work. The drag-and-drop website builder will not work, because it can't run this site's PHP files. A Managed WordPress plan is not the right fit either.
- [ ] Set PHP to **8.3** (Plesk: **PHP Settings** for the domain. cPanel: **Manage > Settings > PHP Version**).
- [ ] Check that these PHP extensions are on (cPanel: **cPanel Admin > Select PHP Version**): `gd`, `exif`, `fileinfo`, `mbstring`, `zip`.
- [ ] In the PHP options, set `upload_max_filesize` to at least `16M`, `post_max_size` to at least `20M`, and `memory_limit` to `384M` if the plan allows it. Phone photos are large.

## 2. Save the data from the old site

These files are made by the admin area and are **not in GitHub**. If they are not copied, those edits are lost.

- [ ] Log in to the old admin area, open the **Export / Import** tab and click **Download backup (.zip)**. Keep the page open until it says Done. It holds:
  - `content.json` (events, board, sponsors, prices)
  - `announcements.json`
  - `flyers.json` and the `flyers/` folder
  - `sport-notices.json` (messages on the sport pages)
  - `sport-photos.json` and the `sport-photos/` folder
  - `standings.json`
  - `photos/` (photo albums) , `album-order.json` (the order they show in), `album-groups.json` (the tiles they sit in, such as Baseball) and `album-names.json` (tiles and albums that were renamed)
- [ ] The zip does **not** include photos sent in by parents that nobody has reviewed yet. Either review them all in the **Uploads** tab first, or copy `uploads/photos/` and `uploads/parent-uploads.json` with the old host's File Manager. These are private, so don't email them or put them in GitHub.
- [ ] Very big albums come as more than one zip file. Keep them all.
- [ ] Some files may not exist. That only means nothing was ever changed in that part of the admin area.

## 3. Put the site files on the new host

- [ ] **First check whether the web folder already holds another website.** If it does, don't copy this site on top of it, because files such as `robots.txt`, `sitemap.xml` and `favicon.png` would be replaced. Use a separate domain or subdomain with its own folder.

Then pick one way:

**A. File Manager or FTP (simplest)**

- [ ] On GitHub, choose **Code > Download ZIP**.
- [ ] Upload it to the web folder in File Manager and extract it.
- [ ] Move everything out of the `dg-site-main` folder, so `newpage.html` sits directly in the web folder. On cPanel, turn on **Show Hidden Files** first so `uploads/.htaccess` moves too.
- [ ] For later changes, upload the changed files again. Nothing updates by itself.

**B. cPanel Git Version Control (easier for later updates, if the plan has it)**

- [ ] Do this while `public_html` is still empty, because cPanel only clones into an empty folder.
- [ ] Choose **Create**, turn on **Clone a Repository**, and enter `https://github.com/richiewaite/dg-site.git` with `public_html` as the path. The repository is public, so no GitHub login is needed.
- [ ] For later changes, open the repository there and click **Update from Remote**. It does not update by itself after a change on GitHub.

**C. Plesk Git (if the plan shows a Git button for the domain)**

- [ ] Add a remote repository with `https://github.com/richiewaite/dg-site.git`, branch `main`, and this site's own web folder as the deployment path.
- [ ] For updates to arrive by themselves, choose automatic deployment and add the webhook address Plesk shows to the GitHub repository (**Settings > Webhooks**). Otherwise click **Pull** after each change.

## 4. Put the data back

Do step 6 (admin password) first, and wait until the new site opens with **https**.

- [ ] Log in to the admin area on the **new** site and open **Export / Import**.
- [ ] Under **Import a backup**, choose the zip file (or all parts together), tick **Photo albums** and **Everything else**, and click **Start import**. Keep the page open until it says **Import finished**.
- [ ] If some files did not import, run the same import again. It skips what is already there.
- [ ] Without the admin area: upload the zip to the web folder in File Manager, extract it there, then **delete the zip** from the server.
- [ ] If you copied parent photos by hand, put them back in `uploads/`.

## 5. Set the home page

The home page is `newpage.html`. `index.html` only sends visitors there.

- [ ] If the new host already has its own `index.html` in the site's folder, delete it so the one from GitHub is used.

- [ ] **Plesk on Windows:** in the domain's hosting or IIS settings, add `newpage.html` to the top of the **default documents** list. (`.htaccess` files do nothing on Windows.)
- [ ] **cPanel or other Linux hosting:** in the web folder, create a file named `.htaccess` (or add to the one already there) with this line:

  ```
  DirectoryIndex newpage.html
  ```

## 6. Set a new admin password

- [ ] If this site sits in a subfolder, such as `httpdocs/dg`, then "the web folder" below means that subfolder.
- [ ] Copy `dg-config.sample.php`, name the copy `dg-config.php`, and replace `change-me` with a **brand-new password**. Do not reuse the old one.
- [ ] Put it in **one** of these places:
  - **Best: outside the public folder.** On Plesk, that is the **Home directory**, in the same list as `httpdocs`, `logs` and `tmp`, but not inside any of them. It can't be opened from the web there. This works whether the site is in `httpdocs` or in a folder directly inside it, such as `httpdocs/dg`.
  - **Also works: inside the web folder**, next to `admin-auth.php`. Use this if login says the password is not configured.
- [ ] Keep only one copy. If there are two, the one outside the web folder is used.
- [ ] Never add `dg-config.php` to GitHub.

## 7. Folder permissions

The site creates its own folders (`photos`, `flyers`, `sport-photos`, `uploads`) the first time an admin logs in, or when something is first saved.

- [ ] Normally there is nothing to do. If saving gives a "folder permissions" error, set folders to `755` and files to `644` in File Manager. Don't use `777`.

## 8. Domain and security certificate

- [ ] **Decide which web address this site will use.** As of December 2026, `dwarfgiraffe.com` shows the league's official WordPress site, hosted at IONOS. Pointing that name here would replace it for visitors.
- [ ] Test on the temporary address or a spare domain before changing any live domain.
- [ ] Add the domain to the new hosting account. Then change its **A record** to the new host's IP address, where its DNS is managed.
- [ ] Leave the **MX records** (email) alone, or email for the domain can stop.
- [ ] Allow up to a day or two for the change to reach everyone.
- [ ] Make sure the site has an **SSL certificate** and opens with `https://`. Check whether it is included in the plan. Don't log in to the admin area until it does, because the password would be sent unprotected.
- [ ] If the address is not `dwarfgiraffe.com`, the search-engine links in the pages, `robots.txt` and `sitemap.xml` still name it and need updating.

### Email for the practice scheduler (Resend)

Do this after the domain's DNS has settled in its new place. Until then the scheduler sends no email, and admins copy each coach's link.

- [ ] Make an account at resend.com and add the domain `mail.dwarfgiraffe.com`. Use that subdomain, not `dwarfgiraffe.com`, so the league's own email is not affected.
- [ ] Resend shows a few DNS records. **Add** them where the domain's DNS is now managed. Don't change or delete any record that is already there.
- [ ] When Resend says the domain is verified, make an API key that can only send.
- [ ] In `dg-config.php` on the server, fill in `resend_key` and `mail_from` (see `dg-config.sample.php`). Never put the key in GitHub or in a chat.
- [ ] On the scheduler's sign-in page, use **Forgot password?** with your own email and check that it arrives.
- [ ] The website's **Contact** form uses the same two lines. Send yourself a test message there and check that it arrives at dgsportsinfo@gmail.com.

## 9. Test the new site

- [ ] The home page opens at the plain web address with its pictures.
- [ ] The basketball, baseball and volleyball pages open.
- [ ] Events, sponsors, flyers and photo albums match the old site.
- [ ] Admin login works with the new password, and a wrong password is refused.
- [ ] Post an announcement. It shows in a private browser window. Delete it.
- [ ] Upload a photo to a test album. It shows on the site. Delete it.
- [ ] Send a photo from the parent page (`/upload/`). It shows in the admin **Uploads** tab. Delete it.
- [ ] Open `/uploads/parent-uploads.json` in the browser **after** that. It must show an error, not a list. If it shows a list, take the site offline until that is fixed.
- [ ] Download a backup from the **Export / Import** tab.

## 10. Finish

- [ ] Take one last backup of the old site, in case anything was edited during the move.
- [ ] Turn off the old site and its Plesk Git connection. Delete the old copy only after the new one has worked for a week or two.
