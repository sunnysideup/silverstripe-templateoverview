<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>$Title</title>
    <style>
        html, body { height: 100%; margin: 0; font-family: sans-serif; font-size: 14px; }
        body { display: flex; flex-direction: column; }
        header { display: flex; gap: 1rem; align-items: center; padding: .4rem .8rem; background: #343a40; color: #fff; }
        header a { color: #fff; }
        header .path { flex: 1; font-weight: bold; }
        .panes { flex: 1; display: flex; min-height: 0; }
        .pane { flex: 1; display: flex; flex-direction: column; min-width: 0; border-right: 2px solid #343a40; }
        .pane:last-child { border-right: 0; }
        .pane h2 { margin: 0; padding: .25rem .8rem; font-size: 13px; background: #e9ecef; }
        .pane iframe { flex: 1; border: 0; width: 100%; }
        .problem { padding: 1rem; color: #721c24; background: #f8d7da; }
    </style>
</head>
<body>
    <header>
        <span class="path">$Path</span>
    </header>
    <% if $Problem %>
        <p class="problem">$Problem</p>
    <% else %>
        <div class="panes">
            <section class="pane">
                <h2>THIS SITE &ndash; <a href="$MySiteUrl" target="_blank" rel="noopener">open</a></h2>
                <iframe src="$MySiteUrl" title="This site"></iframe>
            </section>
            <section class="pane">
                <h2>LIVE &ndash; <a href="$LiveUrl" target="_blank" rel="noopener">open</a> (blank? the live site may refuse frames: use open)</h2>
                <iframe src="$LiveUrl" title="Live site"></iframe>
            </section>
        </div>
    <% end_if %>
</body>
</html>
