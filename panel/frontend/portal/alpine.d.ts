declare module "@alpinejs/csp" {
    const Alpine: {
        data<T extends object>(name: string, factory: () => T): void;
        start(): void;
    };
    export default Alpine;
}
