/**
 * File fields with limits: <input type="file" data-max-files="5" data-max-bytes="..." data-max-total="..."
 * data-too-many="..." data-too-large="...">. The server checks again; this tells people before a long
 * upload, because a form that is too large for PHP comes back empty.
 */
export function limitProblem(files, input) {
    const { maxFiles, maxBytes, maxTotal, tooMany, tooLarge } = input;
    const sizes = Array.from(files, (file) => file.size);

    if (sizes.length > Number(maxFiles)) {
        return tooMany;
    }

    const total = sizes.reduce((sum, size) => sum + size, 0);

    return sizes.some((size) => size > Number(maxBytes)) || (Number(maxTotal) > 0 && total > Number(maxTotal)) ? tooLarge : '';
}

export function checkFileLimits() {
    document.addEventListener('change', (event) => {
        const input = event.target;

        if (input instanceof HTMLInputElement && input.type === 'file' && input.dataset.maxBytes) {
            input.setCustomValidity(limitProblem(input.files, input.dataset));
            input.reportValidity();
        }
    });
}
