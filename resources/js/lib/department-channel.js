// The private websocket channels for orders, the kitchen, spaces, the
// dashboard and staff alerts are one per POS ("kitchen.minibar"), so the
// restaurant and the Massage / Minibar POS never refresh each other's
// screens. The page says which POS it works in (<meta name="pos-department">).
export function posDepartment() {
    return document.querySelector('meta[name="pos-department"]')?.content || 'restaurant';
}

export function departmentChannel(name) {
    return `${name}.${posDepartment()}`;
}
