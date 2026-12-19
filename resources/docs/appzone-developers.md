# AppZone Developers

Official Application Packaging & Development Guide. Created by OnsloAI.

- **Specification:** AppZone .app Package Format 1.0
- **File extension:** `.app`
- **Platform:** AppZone
- **Developer app price:** FREE

## 1. Introduction

Welcome to AppZone Developers, the official application packaging and development guide by OnsloAI.

This guide explains how to create, package, validate and upload applications for AppZone using the `.app` file extension. The goal is to make AppZone applications easy to build, distribute, install and manage.

Upload your finished `.app` file in the **Upload an .app package** box at the top of this page. AppZone checks it, and if anything is wrong it tells you exactly what to fix.

## 2. What is an AppZone .app file?

An AppZone `.app` file is a packaged application containing the files and information AppZone needs to list, install and open your app.

It can contain:

- HTML, CSS and JavaScript
- Images and other assets
- Application settings and data files
- The `appzone.json` manifest (required)
- Your listing: main image, gallery images, prices and developer details
- Documentation, Terms of Service and Privacy Policy

**Important:** an AppZone `.app` file is not a macOS application bundle. It is a custom format made for AppZone.

## 3. How the .app format works

An `.app` file is a ZIP archive with a different extension. Build your app folder, ZIP the **contents** of the folder (not the folder itself), then rename the file from `.zip` to `.app`.

```text
MyApplication.zip   becomes   MyApplication.app
```

AppZone recognizes the `.app` extension and validates everything inside before your app is listed. Renaming a ZIP does not make it a valid app: it must follow the structure below.

## 4. Required project structure

Every AppZone application uses the same layout. Files marked (required) must be present.

```text
MyApplication/
├── appzone.json              (required) the manifest
├── index.html                (required) the app's start page (or the file named in "entry")
├── README.md                 (required) documentation for users
├── LICENSE.txt               optional
│
├── listing/
│   ├── icon.png              (required) square app icon, 512 x 512
│   ├── main.png              (required) main image, 1280 x 720 (16:9)
│   ├── gallery-1.png         (required) at least 1 gallery image
│   ├── gallery-2.png         up to 6 gallery images, 1280 x 720
│   └── ...
│
├── legal/
│   ├── terms.md              (required) your Terms of Service
│   └── privacy.md            (required) your Privacy Policy
│
├── assets/
│   ├── images/
│   ├── icons/
│   └── styles/
├── scripts/
│   └── main.js
├── config/
│   └── settings.json
└── resources/
    └── data.json
```

What each part is for:

- `appzone.json`: required manifest. Tells AppZone everything about your app.
- `index.html`: main entry point for a web app.
- `README.md`: documentation shown to users on your app's Details panel.
- `listing/`: the pictures used in AppZone and My Apps (icon, main image, gallery).
- `legal/`: your Terms of Service and Privacy Policy, shown on your listing.
- `assets/`, `scripts/`, `config/`, `resources/`: your app's own files.

Images may be PNG, JPG or WEBP. SVG is not accepted for listing images.

## 5. The appzone.json manifest

Every AppZone application must include `appzone.json` in the root of the archive.

```json
{
  "format": "appzone",
  "formatVersion": "1.0",
  "name": "my-first-app",
  "displayName": "My First App",
  "version": "1.0.0",
  "description": "A simple AppZone application.",
  "category": "Productivity",
  "type": "web",
  "entry": "index.html",

  "icon": "listing/icon.png",
  "mainImage": "listing/main.png",
  "gallery": ["listing/gallery-1.png", "listing/gallery-2.png"],

  "pricing": {
    "free": false,
    "monthly": "4.99",
    "yearly": "49.99"
  },

  "developer": {
    "name": "Your Name or Company",
    "website": "https://example.com",
    "email": "support@example.com"
  },
  "copyright": "2026 Your Name or Company",

  "createMenuLink": true,
  "window": 1,

  "documentation": "README.md",
  "terms": "legal/terms.md",
  "privacy": "legal/privacy.md",

  "permissions": [],
  "dependencies": []
}
```

### Manifest fields

- `format` (required): always `appzone`.
- `formatVersion` (required): the package spec version. Use `1.0`.
- `name` (required): internal name. Lowercase letters, numbers and dashes, 3 to 60 characters.
- `displayName` (required): the title shown to users, up to 60 characters.
- `version` (required): your app version, like `1.0.0`.
- `description` (required): what your app does, 20 to 2000 characters.
- `category`: shown on your listing, like Productivity, Education, Finance, Lifestyle, Media.
- `type` (required): `web`. Only web apps (HTML, CSS, JavaScript) run in AppZone today.
- `entry` (required): the start page, normally `index.html`.
- `icon` (required): path to the square app icon.
- `mainImage` (required): path to the main listing image.
- `gallery` (required): 1 to 6 gallery image paths.
- `pricing.free` (required): `true` for a free app, `false` for a paid app.
- `pricing.monthly`: monthly price in US dollars, like `"4.99"`. Required when `free` is `false`.
- `pricing.yearly`: yearly price in US dollars, like `"49.99"`. Optional.
- `developer.name` (required): developer or company name shown on the listing.
- `developer.website` (required): your website. Must start with `https://`.
- `developer.email` (required): support email address for your users.
- `copyright` (required): copyright year and owner, like `2026 Your Company`.
- `createMenuLink` (required): `true` adds a link to your app in the user's menu after they install it; `false` keeps it only in My Apps.
- `window` (required): how your app opens. `1` = in the big window, `2` = with a narrow side window next to the big window, `3` = full screen.
- `documentation` (required): path to your documentation (README.md).
- `terms` (required): path to your Terms of Service.
- `privacy` (required): path to your Privacy Policy.
- `permissions`: leave empty (`[]`). Permissions are not available yet.
- `dependencies`: leave empty (`[]`). Bundle everything your app needs inside the package.

## 6. Building your first app

### Step 1: Create a project folder

```text
MyFirstApp/
```

### Step 2: Create index.html

```html
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>My First AppZone App</title>
</head>
<body>
    <h1>Welcome to AppZone!</h1>
    <p>My first application was created with OnsloAI.</p>
</body>
</html>
```

### Step 3: Create appzone.json

Copy the example manifest from section 5 and change the values to match your app.

### Step 4: Add your listing images, README and legal files

Put `icon.png`, `main.png` and your gallery images in `listing/`, write `README.md`, and add `legal/terms.md` and `legal/privacy.md`.

### Step 5: Check your project

```text
MyFirstApp/
├── appzone.json
├── index.html
├── README.md
├── listing/icon.png
├── listing/main.png
├── listing/gallery-1.png
├── legal/terms.md
└── legal/privacy.md
```

### Step 6: Package your application

ZIP the contents of the folder and rename `MyFirstApp.zip` to `MyFirstApp.app`. Your AppZone package is ready to upload.

## 7. Converting ZIP files to .app

Renaming a ZIP file does not automatically make it a valid AppZone application. The archive must contain a valid `appzone.json` and every required file.

### Method A: Windows PowerShell

```text
Compress-Archive -Path .\MyFirstApp\* -DestinationPath .\MyFirstApp.zip
Rename-Item .\MyFirstApp.zip MyFirstApp.app
```

### Method B: macOS or Linux

```text
cd MyFirstApp
zip -r ../MyFirstApp.zip .
cd ..
mv MyFirstApp.zip MyFirstApp.app
```

### Method C: Python

```python
import os
import zipfile

folder = "MyFirstApp"
output = "MyFirstApp.app"

with zipfile.ZipFile(output, "w", zipfile.ZIP_DEFLATED) as app:
    for root, dirs, files in os.walk(folder):
        for filename in files:
            filepath = os.path.join(root, filename)
            archive_path = os.path.relpath(filepath, folder)
            app.write(filepath, archive_path)

print("AppZone application created:", output)
```

## 8. Packaging different types of apps

### Web applications

```text
WebApp/
├── appzone.json
├── index.html
├── style.css
└── script.js
```

Set `"type": "web"` in the manifest.

### Frontend framework apps (React, Vue, Angular)

Package the final production build, not your source code, and point `entry` at the built start page:

```text
FrontendApp/
├── appzone.json
└── dist/
    ├── index.html
    └── assets/
```

```json
{ "type": "web", "entry": "dist/index.html" }
```

### Python and other server apps

Server-side apps (Python, PHP, Node and others) do not run in AppZone. Package a web front end that talks to your own hosted server instead.

### Existing ZIP apps

- Extract it.
- Check its folder structure against section 4.
- Add `appzone.json`.
- Confirm the entry point exists.
- Add the listing images, README and legal files.
- Repackage the contents and rename the file to `.app`.

## 9. Validation: what AppZone checks

Every upload is checked. An app is rejected if any of these fail, and you are told which one:

- The file ends in `.app` (or `.zip`) and is a valid ZIP archive.
- The package is at most 50 MB, has at most 2,000 files, and unpacks to at most 200 MB.
- `appzone.json` is in the root and is valid JSON with every required field.
- The entry page, icon, main image, gallery images, README, terms and privacy files all exist.
- Images are real PNG, JPG or WEBP files.
- Prices are valid: paid apps need a monthly price; free apps have no prices.
- The developer website starts with `https://` and the email address is valid.
- `window` is 1, 2 or 3.
- No unsafe paths: no `..`, no absolute paths, no links, no hidden system files.
- No server or executable files. These are rejected: `.php`, `.phtml`, `.phar`, `.cgi`, `.pl`, `.py`, `.rb`, `.sh`, `.bat`, `.cmd`, `.exe`, `.dll`, `.so`, `.jar`, `.htaccess`, `.htpasswd`.

Recommended process:

```text
Developer creates app
        |
        v
appzone.json, listing images, README and legal files added
        |
        v
Contents packaged as ZIP and renamed to .app
        |
        v
Uploaded in Developer > Upload an .app package
        |
        v
AppZone validates the package
        |
        v
Accepted and listed in AppZone, or rejected with the reason
```

## 10. Security

How AppZone keeps users safe:

- Every uploaded `.app` file is validated before it is accepted.
- Malformed manifests are rejected.
- Unsafe paths are refused, so a package can never write outside its own folder.
- Size and file-count limits stop oversized packages.
- Never execute developer-supplied PHP, Python, shell or other server code. Only static web files are served.
- Apps run in a sandbox: they cannot read the user's ONSLO AI account, cookies, messages or files.
- Package files are stored outside the public website and served one by one with safe content types.

Coming later: developer verification, package signing, malware scanning and app permissions.

## 11. Troubleshooting

- **AppZone does not recognize the file:** check that the extension is `.app`.
- **Invalid package:** make sure the archive is a normal ZIP file.
- **Missing manifest:** put `appzone.json` in the root of the archive, not inside a folder.
- **Invalid JSON:** check commas, quotation marks and brackets.
- **Application does not start:** check the `entry` path in the manifest.
- **Missing images:** check the `icon`, `mainImage` and `gallery` paths and that the files are PNG, JPG or WEBP.
- **Extraction fails:** check the archive is not damaged and file paths are simple.
- **Unsupported application type:** only `web` apps run in AppZone today.

## 12. Updating an app

To publish a new version, raise the `version` number in `appzone.json`, keep the same `name`, and upload the new `.app` file. AppZone replaces your app's files and listing with the new version.

## Final notes

The most important rule is consistency: every application follows the same packaging rules, so AppZone can identify, validate and manage applications reliably.

Created by OnsloAI. Project: AppZone. Documentation: AppZone Developers. Specification: AppZone .app Package Format 1.0.
