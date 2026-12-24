<?php

return [
    /*
     * Every event carries a source label. source.app is the name of the
     * application that wrote it, set here: lowercased, limited to a-z, 0-9,
     * '.', '_' and '-' (anything else becomes '-'), and cut to 64 characters.
     * A blank value stores no app name.
     *
     * source.runtime is 'http', 'queue', 'schedule' or 'cli'. It is detected
     * when the event is captured, so it has no setting. An entry point that
     * detection cannot read, such as a crontab command, can declare it in code
     * with SourceContext::useRuntime() or SourceContext::asRuntime().
     */
    'source_app' => env('ELASTIC_AUDIT_SOURCE_APP', env('LOG_SOURCE_APP')),
];
