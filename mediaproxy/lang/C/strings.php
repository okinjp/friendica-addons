<?php

// English (source strings, identity)

$a->strings['Save Settings'] = 'Save Settings';
$a->strings['Media proxy URL'] = 'Media proxy URL';
$a->strings['Base URL of a Misskey-compatible media proxy, e.g. https://media.example.com/proxy. Must use https. Leave empty to disable the addon.'] = 'Base URL of a Misskey-compatible media proxy, e.g. https://media.example.com/proxy. Must use https. Leave empty to disable the addon.';
$a->strings['Preview form'] = 'Preview form';
$a->strings['Which proxy form timeline previews use. "Static" is the first frame at 498x422 (the Misskey thumbnail form). "Image" keeps animation and dimensions. "Hybrid" keeps animation only for animated images up to the size limit below and uses the static form for everything else.'] = 'Which proxy form timeline previews use. "Static" is the first frame at 498x422 (the Misskey thumbnail form). "Image" keeps animation and dimensions. "Hybrid" keeps animation only for animated images up to the size limit below and uses the static form for everything else.';
$a->strings['Hybrid (recommended)'] = 'Hybrid (recommended)';
$a->strings['Static thumbnails only'] = 'Static thumbnails only';
$a->strings['Full image form only'] = 'Full image form only';
$a->strings['Hybrid animation size limit (bytes)'] = 'Hybrid animation size limit (bytes)';
$a->strings['In hybrid mode, animated images whose original is at most this many bytes keep their animation; larger ones become static thumbnails. 1048576 = 1 MiB.'] = 'In hybrid mode, animated images whose original is at most this many bytes keep their animation; larger ones become static thumbnails. 1048576 = 1 MiB.';
$a->strings['Also rewrite sensitive posts'] = 'Also rewrite sensitive posts';
$a->strings['Off by default. A rewritten URL leaves a copy of the image in the proxy cache that deleting the post cannot recall.'] = 'Off by default. A rewritten URL leaves a copy of the image in the proxy cache that deleting the post cannot recall.';
$a->strings['Public posts only'] = 'Public posts only';
$a->strings['On by default. Turning this off also rewrites unlisted posts. Private (followers-only and direct) posts are never rewritten.'] = 'On by default. Turning this off also rewrites unlisted posts. Private (followers-only and direct) posts are never rewritten.';
