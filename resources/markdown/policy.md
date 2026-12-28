_Last updated: 2026-12-29_

This policy explains what Dot.Press stores about you and your work, what it does with it, who can see it and how to have it corrected or deleted. Dot.Press is run by **BluePin Media, trading as BluPin Inc** ("we", "us") and is part of the Dot ecosystem. It is written with South Africa's **Protection of Personal Information Act 4 of 2013 (POPIA)** in mind.

## 1. Who is responsible

BluePin Media is the responsible party for the personal information in Dot.Press. Questions, requests and complaints go to our Information Officer at privacy@infodot.co.za, the same address InfoDot uses.

## 2. What Dot.Press stores

**Your account.** Your name, your email address, the identifier of your InfoDot account (see section 4) and the teams you belong to, with your role in each. If your account has a password, only a salted hash of it is stored, never the password.

**Your decks.** Everything you put in a deck: slide text, notes, charts and their data, tables, themes and brand kits. Each deck keeps restore points (the latest 40 automatic ones, plus any you name) so you can go back.

**Files you upload.** Pictures, video, audio and other files you add to a deck. Still pictures are re-encoded when you upload them, which removes hidden details such as the place a photo was taken. Video, audio and animated GIF files are stored exactly as uploaded, including any details they carry (a phone video can hold the place it was filmed), and are shown that way to everyone who can open the deck, including people with a share link.

**Comments, reviews and approvals.** Comments on slides, review requests and the decisions people record on them, with the name of the person and the time.

**Activity.** A record on each deck of who did what and when, for example "shared", "exported" or "restored a version".

**Changes in flight.** While people edit, each change is written to a short log so editors stay in step. Entries older than 14 days are deleted. The clean-up runs while Dot.Press is in use, at most once an hour, so an entry can last a little past 14 days when nobody is signed in.

**Presenting.** A presenting session stores which slide is showing, so a phone remote and people following along can keep up. A list of who has a deck open right now is shown to people who can open that deck.

**Exports.** When you export a deck, the finished PowerPoint or PDF file can be downloaded for 24 hours. After that it can no longer be downloaded, and the file is deleted by the same hourly clean-up, usually within an hour of expiring.

**AI records.** When you ask for an outline or a suggestion, we keep your prompt, a shortened copy of the answer, token counts, timing and whether our safety checks blocked the request. After 90 days the prompt and answer text are deleted; the record that a request was made, with its counts, stays so daily limits can be applied. See section 5.

**Technical information.** Your IP address and browser details, tied to your sign-in session, to keep you signed in, to show you your browser sessions and to protect against abuse.

**Backups.** The database is copied on the server, and the copy checked, before every update of Dot.Press; the newest 14 copies are kept. These copies sit on the same server as Dot.Press, in its private storage folder, as files only the server account can read; they are not encrypted. They protect against a failed update or a mistaken deletion, not against the loss of the server.

## 3. Why we use it

- To let you sign in and to keep you signed in.
- To store, edit, share, present, export and restore your decks.
- To show collaborators the comments, reviews and activity that belong to a deck.
- To run the review and the suggestions you ask for.
- To keep Dot.Press secure, to limit abuse and to recover from failures.

We do not sell your information and we do not use it for advertising. Dot.Press has no analytics or tracking scripts.

## 4. Signing in through InfoDot

Dot.Press accounts come from InfoDot, and you sign in to Dot.Press with your InfoDot account (central sign-in, using the OpenID Connect standard). When you choose to sign in, Dot.Press sends you to InfoDot; after you sign in there, InfoDot sends you back with a single-use code, and Dot.Press exchanges that code directly with InfoDot for a signed statement of who you are: your InfoDot account identifier, your name and your email address, and whether InfoDot has verified that address. Your InfoDot password is never sent to Dot.Press. When Dot.Press is opened from a link inside InfoDot, InfoDot may instead hand over a short-lived, single-use token in a form post, so it is never in a web address; Dot.Press checks it with InfoDot in the same way.

The first time, this creates your Dot.Press account from the name and email address InfoDot holds, or links an existing Dot.Press account with the same verified address (or one you confirm with a code sent to that address) to your InfoDot account. Dot.Press keeps your InfoDot account identifier to recognise you next time.

**Your email address follows InfoDot.** InfoDot manages your email address. At every central sign-in Dot.Press copies the address InfoDot sends into your Dot.Press account, so a change you make in InfoDot reaches Dot.Press the next time you sign in; you cannot change it in Dot.Press itself. The only exception: if another Dot.Press account already holds that address, the copy is skipped and logged so that no account can take over another's address.

**Team changes from InfoDot.** When you are added to, removed from or given a new role in a company team on InfoDot, InfoDot may tell Dot.Press, which then updates your membership of the matching Dot.Press team. These messages are signed, carry your email address and role, and are checked before anything changes.

When you sign out of InfoDot, InfoDot can tell Dot.Press to end your Dot.Press sessions too.

## 5. Suggestions and AI

The review, the outline builder and the suggestions run as plain rules on our server. Your text is not sent to anyone else for that. **This is how Dot.Press runs unless it has been set up otherwise: the model is off by default.**

**If model mode is switched on.** A language model is used only if the server has been set up for one (the provider set to Anthropic and an Anthropic key installed), and then only when you ask for something that needs it: an outline, a generated slide or deck, a rewrite or a suggestion. The model provider is **Anthropic, PBC**, through its API at api.anthropic.com. What is sent is the text needed for the answer and nothing more: the brief or source text you pasted for an outline, your request, and the text of the deck, section or slide you asked about (titles, body text, notes where the feature uses them). Your name, email address, account details and uploaded files are not sent. Every answer says whether it came from local rules or from a model. Whether model mode is on depends on how the server is set up, not on anything you can change in your account.

**Transfer outside South Africa.** Anthropic processes requests on servers outside South Africa, mainly in the United States, so any personal information in that text leaves the country. Section 72 of POPIA allows this only on the grounds it lists, and model mode is switched on only on those grounds: Anthropic is bound by its commercial and data processing terms with us, which must give protection substantially similar to POPIA's (under those terms, at the time of writing, API inputs and outputs are not used to train Anthropic's models), and the transfer is needed to give you the answer you asked for. If you do not want your text to leave South Africa, do not use these features while model mode is on, or ask us at privacy@infodot.co.za to turn it off.

Nothing a model or a rule suggests changes your deck until you accept it.

## 6. Who can see your decks

You choose, for each deck: private (you and the people you name), your team, or anyone with a link.

**Link sharing.** A link contains a 40 character random code. Anyone who has the link can open the deck, so treat it like a key. You can protect a link with a password (stored as a hash) and give it an expiry date. People who open the link see the slides only: no speaker notes, comments, versions or hidden slides. Turning link sharing off, or letting the link expire, makes it answer "not found" and an old link never works again. Shared pages are marked so search engines do not index them, are not cached, and do not pass the link to other sites.

**Presenting links.** The audience link and the phone remote link of a live session work for whoever has them, for up to 12 hours. They stop sooner when you end the session, when the deck is archived, or when the person who started the session loses access to the deck. The audience link shows the slides only, never speaker notes.

**Teams.** People in your team see the decks you share with the team, with the rights their role gives them.

**Comments and activity** are visible to everyone who can open the deck.

**Pictures and media placed by web address.** An editor can place a picture, video or sound by its web address instead of uploading it. Everyone who opens the deck, including people with a share link, then loads that item from the other site, which can see their IP address and browser details, as with any web page that shows a picture from elsewhere. Files uploaded to Dot.Press are served by Dot.Press itself.

## 7. Exports, imports and files you download

Exports and the offline present package are built on the server and handed to you. Once you have the file, it is outside our control: it holds your content in full, so store and share it with care. When you import a PowerPoint file or chart data from a spreadsheet, the file is read on the server and its content becomes part of a deck.

## 8. How long we keep it

We keep your account and decks while your account is active. Deleting a deck deletes its slides, restore points, comments, activity and shared links. Deleting your account deletes the teams you own, with every deck, file and comment inside them, your comments and reviews everywhere else, your notifications, and the export files you made; the uploaded files are deleted from the server straight away. Deleting a team does the same for that team. Download anything you want to keep first.

**What stays after you delete your account.** Decks you made in a team you do not own stay with that team, because they are the team's work, and so do the files and changes you added to other people's decks; they no longer name you. Records that stay with other people stop naming you too: deck activity (for example "shared with you" or "review requested from you"), the notifications other people received about something you did, and @mentions of you in other people's comments then read "Former member", and a notification about a comment of yours keeps no excerpt of it. A number that identified your account inside Dot.Press stays on those records, but nothing links it to you any more. Copies made before the deletion are not edited: database backups (section 2) keep your details until newer copies replace them, and files people exported or downloaded earlier are outside our control.

Some copies last longer: database backups until newer copies replace them (see section 2), the change log for up to 14 days and export files for about 24 hours. We may keep records the law requires us to keep.

## 9. Security

Passwords are stored as hashes. Files are served through signed addresses and every request is checked against your team and role. Pages carry browser protections such as content security headers. No system is perfectly secure, and we cannot promise it.

## 10. Your rights under POPIA

Subject to the law, you may:

- ask what personal information we hold about you;
- ask us to correct it;
- ask us to delete it;
- object to how we use it;
- complain to the Information Regulator of South Africa.

You can download a copy of your own records at any time from your profile page, under Your data. Write to privacy@infodot.co.za to use any of these rights.

## 11. Cookies

Dot.Press sets only the cookies it needs to work. The Cookie policy lists them.

## 12. Changes

If we change this policy in a way that matters, we update the date at the top and, where it is fitting, tell you directly.

## 13. Contact

privacy@infodot.co.za
