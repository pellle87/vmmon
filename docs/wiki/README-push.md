These files are the pages of the GitHub wiki. GitHub only creates the wiki repository after the first page has been made in the web interface (Wiki tab → Create the first page, save anything). After that:

    git clone https://github.com/pellle87/vmmon.wiki.git
    cp docs/wiki/*.md vmmon.wiki/ && rm vmmon.wiki/README-push.md
    cd vmmon.wiki && git add -A && git commit -m "Wiki pages" && git push
