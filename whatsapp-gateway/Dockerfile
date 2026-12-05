FROM node:22-alpine

WORKDIR /app
ENV NODE_ENV=production

COPY package.json package-lock.json ./
RUN npm ci --omit=dev && npm cache clean --force

COPY src ./src

# La sesión de WhatsApp se guarda en /app/auth (volumen).
RUN mkdir -p /app/auth && chown -R node:node /app
USER node

ENV AUTH_DIR=/app/auth PORT=3000
EXPOSE 3000
CMD ["node", "src/index.js"]
