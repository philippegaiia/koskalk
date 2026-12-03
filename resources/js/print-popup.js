/**
 * Show a quiet placeholder in a print popup while its sheet is prepared.
 * The popup is about:blank, so it has no stylesheet: style it inline in the
 * app's surface and ink colours so the wait does not look like a broken page.
 */
export function showPrintPreparing(popup, title, message) {
    if (!popup || popup.closed) {
        return;
    }

    const documentRef = popup.document;
    documentRef.title = title;

    Object.assign(documentRef.body.style, {
        margin: '0',
        minHeight: '100vh',
        display: 'grid',
        placeItems: 'center',
        background: '#f6f5f0',
        color: '#6b6559',
        fontFamily: 'system-ui, -apple-system, "Segoe UI", sans-serif',
        fontSize: '14px',
    });

    const status = documentRef.createElement('p');
    status.setAttribute('role', 'status');
    status.textContent = message;
    documentRef.body.replaceChildren(status);
}
