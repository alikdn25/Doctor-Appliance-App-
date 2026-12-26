/** One key per action, sent with it: the same tap sent twice is saved once on the server. */
export const newKey = () =>
    `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
