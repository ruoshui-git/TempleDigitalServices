const port = Number(process.env.TDS_DEV_PORT_BLOCK ?? 8300);

export const serviceDesk = `https://127.0.0.1:${port + 1}`;
export const checkCollect = `https://127.0.0.1:${port + 2}`;
export const memberHttp = `http://127.0.0.1:${port + 3}`;
