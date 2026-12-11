/*
 * The formulas of a ```scene block: numbers written as formulas of the time t, in seconds.
 * Same grammar as App\Scene\Formula, which already checked them on the server; parsed here into closures, never
 * eval() (the CSP forbids it, and the text comes from the model).
 *
 *     expression := term (("+" | "-") term)*
 *     term       := unary (("*" | "/") unary)*
 *     unary      := ("-" | "+") unary | primary ("^" unary)?
 *     primary    := number | "t" | "pi" | function "(" expression ("," expression)* ")" | "(" expression ")"
 */
const FUNCTIONS = {
    sin: Math.sin, cos: Math.cos, tan: Math.tan, asin: Math.asin, acos: Math.acos, atan: Math.atan,
    sqrt: Math.sqrt, abs: Math.abs, min: Math.min, max: Math.max,
};

/** A formula as a function of t; it throws on a text the server would have refused. */
export function formula(text) {
    const tokens = String(text).match(/\d+(?:\.\d+)?|\.\d+|[a-z_]+|[-+*/^(),]|\S/gi) ?? [];
    let position = 0;
    const peek = () => tokens[position];
    const take = () => {
        if (position >= tokens.length) {
            throw new Error(`Incomplete formula: ${text}`);
        }

        return tokens[position++];
    };
    const expect = (token) => {
        if (take() !== token) {
            throw new Error(`"${token}" expected: ${text}`);
        }
    };

    const expression = () => {
        let left = term();
        while ('+' === peek() || '-' === peek()) {
            const plus = '+' === take();
            const [a, b] = [left, term()];
            left = plus ? (t) => a(t) + b(t) : (t) => a(t) - b(t);
        }

        return left;
    };
    const term = () => {
        let left = unary();
        while ('*' === peek() || '/' === peek()) {
            const times = '*' === take();
            const [a, b] = [left, unary()];
            left = times ? (t) => a(t) * b(t) : (t) => a(t) / b(t);
        }

        return left;
    };
    const unary = () => {
        if ('-' === peek() || '+' === peek()) {
            const minus = '-' === take();
            const value = unary();

            return minus ? (t) => -value(t) : value;
        }
        const base = primary();
        if ('^' === peek()) {
            take();
            const exponent = unary();

            return (t) => base(t) ** exponent(t);
        }

        return base;
    };
    const primary = () => {
        const token = take();
        if (/^(\d|\.\d)/.test(token)) {
            const number = Number(token);

            return () => number;
        }
        if ('(' === token) {
            const value = expression();
            expect(')');

            return value;
        }
        const name = token.toLowerCase();
        if ('t' === name) {
            return (t) => t;
        }
        if ('pi' === name) {
            return () => Math.PI;
        }
        const call = FUNCTIONS[name];
        if (!call) {
            throw new Error(`Unknown name "${token}": ${text}`);
        }
        expect('(');
        const args = [expression()];
        while (',' === peek()) {
            take();
            args.push(expression());
        }
        expect(')');

        return (t) => call(...args.map((arg) => arg(t)));
    };

    const value = expression();
    if (position < tokens.length) {
        throw new Error(`Unexpected "${tokens[position]}": ${text}`);
    }

    return value;
}
