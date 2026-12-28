/** Shows the notice from the template in place of the map; the technical detail goes to the browser console only. */
export function renderMapError(container, template, error) {
    console.error(error);
    container.replaceChildren(template.content.cloneNode(true));
}
