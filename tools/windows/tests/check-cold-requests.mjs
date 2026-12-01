import { readFileSync } from "node:fs";
import { get as getHttp } from "node:http";
import { get as getHttps } from "node:https";

const [caPath, serviceDesk, checkCollect, memberPage] = process.argv.slice(2);
const ca = readFileSync(caPath);
const urls = [new URL("/login", serviceDesk), new URL("/login", checkCollect), new URL(memberPage)];
const requestsPerPage = 10;

function probe(url) {
  const get = url.protocol === "https:" ? getHttps : getHttp;
  return new Promise((resolve, reject) => {
    const signal = AbortSignal.timeout(15_000);
    // Use a separate connection for each visitor, with no cookies or retries.
    const request = get(url, { agent: false, ca, signal }, async (response) => {
      try {
        const html = response.headers["content-type"]?.startsWith("text/html");
        const ok = response.statusCode === 200 && html;
        let body = "";
        response.setEncoding("utf8");
        for await (const chunk of response) {
          if (ok) continue;
          body += chunk;
          if (body.length > 4096) break;
        }
        if (ok) {
          resolve();
          return;
        }
        const errorId = body.match(/"error_id"\s*:\s*"([0-9A-HJKMNP-TV-Z]{26})"/i)?.[1];
        const detail = errorId ? ` (error_id ${errorId})` : "";
        reject(new Error(`expected HTTP 200 HTML, got HTTP ${response.statusCode}${detail}`));
      } catch (error) {
        reject(error);
      }
    });
    request.on("error", reject);
  });
}

const results = await Promise.allSettled(
  urls.flatMap((url) =>
    Array.from({ length: requestsPerPage }, async () => {
      try {
        await probe(url);
      } catch (error) {
        throw new Error(`${url.origin}${url.pathname}: ${error.message}`);
      }
    }),
  ),
);
const failures = results.filter((result) => result.status === "rejected");
for (const failure of failures) console.error(failure.reason.message);
console.log(
  `Concurrent startup pages: ${results.length - failures.length}/${results.length} returned HTTP 200 HTML.`,
);
process.exitCode = failures.length ? 1 : 0;
