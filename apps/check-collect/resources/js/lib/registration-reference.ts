export function registrationReference(id: string) {
    const reference = id.slice(-8).toUpperCase();
    return `${reference.slice(0, 4)}-${reference.slice(4)}`;
}
