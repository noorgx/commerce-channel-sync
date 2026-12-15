FROM node:24-alpine
WORKDIR /sim
COPY package.json package-lock.json* ./
RUN npm install --omit=dev --no-audit --no-fund
COPY . .
USER node
EXPOSE 4010
HEALTHCHECK --interval=5s CMD wget -qO- http://127.0.0.1:4010/sim/health || exit 1
CMD ["node", "server.js"]
