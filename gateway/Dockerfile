FROM nginx:alpine

COPY gateway/nginx/railway.conf /etc/nginx/railway.conf.template
COPY gateway/nginx/railway-entrypoint.sh /usr/local/bin/railway-entrypoint
RUN chmod +x /usr/local/bin/railway-entrypoint

ENTRYPOINT ["/usr/local/bin/railway-entrypoint"]
CMD ["nginx", "-g", "daemon off;"]
