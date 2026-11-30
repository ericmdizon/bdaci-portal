BDACI Board & Committee Portal: questions and answers
(Running list. Last updated November 20, 2026.)

1. Once someone's "Request access" is approved, is it permanent?
Yes. Approved access stays in place until a Portal Admin removes it. Admins can revoke access at any time from the Authorized Users screen, and the person is signed out right away.

2. Is the second sign-in check by email only? No SMS?
Yes, email only. No SMS and no authenticator app.
- Email and password sign-in: after the password, a 6-digit code is emailed. It expires in 10 minutes and allows 5 tries.
- Microsoft 365 or Google sign-in: no emailed code by default, because Microsoft and Google apply their own multi-factor checks. An admin setting can require the emailed code for these too.
- The website must send email reliably for the codes to arrive, so an SMTP email plugin will be set up before launch.

3. How is the Next Meeting card on the home page filled in?
A Portal Admin adds each meeting in WordPress: the group (Board, Education, Finance or other), date and time, location, an optional Teams link, and the agenda and meeting package from the portal's private documents. The first set of meetings comes from the Meetings tab of the content checklist.
The card then shows:
- only upcoming meetings the person is allowed to see (committee meetings only to that committee; Finance meetings also to the board)
- the next Board meeting first for Board Members
- otherwise the soonest meeting the person is invited to
- never social events (they appear in the calendar only)
It moves on to the next meeting automatically once a meeting ends. Each person's RSVP (Attending, Regrets or Tentative) is saved, and the Secretary and Portal Admins see the replies.

Question for BDACI
- Meetings: should a Portal Admin enter meetings in the portal (simplest), or should the portal read them from a shared Microsoft 365 calendar so they're only entered once? The calendar option needs a Microsoft 365 admin to set up.
