/** "Dizon" as "D.", the way Profile::middleInitial() prints it on certificates. */
export const middleInitial = (name: string | null | undefined): string => {
    const [first] = (name ?? '').trim();

    return first ? `${first.toUpperCase()}.` : '';
};
