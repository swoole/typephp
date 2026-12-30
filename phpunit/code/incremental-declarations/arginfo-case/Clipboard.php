<?php

#[ClipboardMetadata]
function desktop_clipboard_plugin(): int
{
    return webview_clipboard_read(41);
}

function main(): void
{
    echo desktop_clipboard_plugin(), "\n";
}
