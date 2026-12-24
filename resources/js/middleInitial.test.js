import { expect, it } from 'vitest';
import { middleInitial } from './middleInitial';

it('shortens a middle name to its initial, and leaves none out', () => {
    expect(middleInitial(' dela Cruz ')).toBe('D.');
    expect(middleInitial('Ñunez')).toBe('Ñ.');
    expect(middleInitial('')).toBe('');
    expect(middleInitial(null)).toBe('');
});
