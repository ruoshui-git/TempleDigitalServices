const port = Number(process.env.TDS_DEV_PORT_BLOCK ?? 8300);
const windowsPort = process.env.TDS_WINDOWS_SMOKE_PORT_BASE;

export const serviceDesk = process.env.TDS_TEST_SERVICE_DESK_ORIGIN
  ?? `https://127.0.0.1:${windowsPort ? Number(windowsPort) + 1 : port + 1}`;
export const checkCollect = `https://127.0.0.1:${windowsPort ? Number(windowsPort) + 11 : port + 2}`;
export const memberHttp = `http://127.0.0.1:${windowsPort ? Number(windowsPort) + 10 : port + 3}`;
export const mockForm = `https://127.0.0.1:${windowsPort ? Number(windowsPort) + 2 : port + 4}/mock-form`;
