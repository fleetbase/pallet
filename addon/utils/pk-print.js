/**
 * Prints drawn pages through the browser. `pages` are elements on this screen (an SVG each), copied into a frame of their
 * own so nothing else of the console comes out; `size` is the paper in millimetres.
 */
export function printPages(pages, { width, height, title }) {
    const frame = document.createElement('iframe');
    frame.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0';
    frame.setAttribute('aria-hidden', 'true');
    document.body.append(frame);

    const paper = frame.contentDocument;
    const style = paper.createElement('style');
    style.textContent = `@page{size:${width}mm ${height}mm;margin:0}html,body{margin:0}svg{display:block;width:${width}mm;height:${height}mm;break-after:page}svg:last-child{break-after:auto}`;
    paper.title = title;
    paper.head.append(style);
    pages.forEach((page) => paper.body.append(paper.importNode(page, true)));

    return new Promise((resolve) => {
        const done = () => {
            resolve();
            setTimeout(() => frame.remove(), 1000);
        };
        frame.contentWindow.addEventListener('afterprint', done, { once: true });
        frame.contentWindow.focus();
        frame.contentWindow.print();
        // a browser that never says it is finished still gets its frame cleared away
        setTimeout(done, 60000);
    });
}
