FROM nginx:stable-alpine
COPY nginx/nginx.conf /etc/nginx/nginx.conf
COPY nginx/final.conf /etc/nginx/conf.d/default.conf
COPY www/ /var/www/html/
USER nginx
EXPOSE 8080
# Static configuration requires no root-time entrypoint scripts or template writes.
ENTRYPOINT ["nginx"]
CMD ["-g", "daemon off;"]
