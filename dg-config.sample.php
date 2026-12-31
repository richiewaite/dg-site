<?php
// Copy this file to dg-config.php and set the real password.
// Best place: one folder ABOVE the web root (on Plesk: the Home directory that contains httpdocs/), so it can never be served.
// A copy next to admin-auth.php also works; dg-config.php is gitignored.
return [
    'admin_password' => 'change-me',

    // Email: the practice scheduler (invites, new passwords, booking notices) and the website's contact form. It stays off until both lines are filled in.
    // Get the key from resend.com. The address must be on the domain verified there.
    // 'resend_key' => '',
    // 'mail_from'  => 'Dwarf Giraffe Practices <no-reply@mail.dwarfgiraffe.com>',

    // Contact form messages go to dgsportsinfo@gmail.com. To send them somewhere else, fill this in.
    // 'contact_to' => '',
];
